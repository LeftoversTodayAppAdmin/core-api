<?php

use Fleetbase\Models\ApiCredential;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;

// Records update() calls instead of writing, and can fail the write the way a
// Galera node does when another node wrote the same row first.
class TrackLastUsedCredentialSpy extends ApiCredential
{
    public array $updates       = [];
    public ?Throwable $failWith = null;

    public function update(array $attributes = [], array $options = []): bool
    {
        if ($this->failWith) {
            throw $this->failWith;
        }
        $this->updates[] = $attributes;

        return true;
    }
}

function track_last_used_credential(?string $lastUsedAt): TrackLastUsedCredentialSpy
{
    $credential = new TrackLastUsedCredentialSpy();
    $credential->setDateFormat('Y-m-d H:i:s');
    $credential->setRawAttributes(['uuid' => 'credential-1', 'last_used_at' => $lastUsedAt], true);

    return $credential;
}

function track_last_used_query_exception(string $message, string|int $code): QueryException
{
    $pdo = new PDOException($message);
    (new ReflectionProperty(PDOException::class, 'code'))->setValue($pdo, $code);

    return new QueryException('mysql', 'update `api_credentials` set `last_used_at` = ?', [], $pdo);
}

beforeEach(function () {
    bind_test_container();
    Carbon::setTestNow(Carbon::parse('2026-12-07 12:00:00', 'UTC'));
});

afterEach(function () {
    Carbon::setTestNow();
});

it('skips the last_used_at write when the stored value is less than a minute old', function () {
    $credential = track_last_used_credential('2026-12-07 11:59:30');

    expect($credential->trackLastUsed())->toBeFalse()
        ->and($credential->updates)->toBe([]);
});

it('writes last_used_at when the stored value is older than a minute or missing', function (?string $lastUsedAt) {
    $credential = track_last_used_credential($lastUsedAt);

    expect($credential->trackLastUsed())->toBeTrue()
        ->and($credential->updates)->toHaveCount(1)
        ->and($credential->updates[0]['last_used_at']->toDateTimeString())->toBe('2026-12-07 12:00:00');
})->with([
    'never used'       => [null],
    'used 61 s ago'    => ['2026-12-07 11:58:59'],
    'used yesterday'   => ['2026-12-06 12:00:00'],
]);

it('ignores a deadlock on the last_used_at write instead of failing the request', function () {
    $credential           = track_last_used_credential('2026-12-07 11:00:00');
    $credential->failWith = track_last_used_query_exception('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction', '40001');

    expect($credential->trackLastUsed())->toBeFalse();
});

it('still throws other database errors from the last_used_at write', function () {
    $credential           = track_last_used_credential('2026-12-07 11:00:00');
    $credential->failWith = track_last_used_query_exception("SQLSTATE[42S22]: Column not found: 1054 Unknown column 'last_used_at'", '42S22');

    $credential->trackLastUsed();
})->throws(QueryException::class);
