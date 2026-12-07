<?php

namespace Illuminate\Foundation\Exceptions {
    if (!class_exists(Handler::class)) {
        class Handler
        {
            public function __construct(protected mixed $container = null)
            {
            }

            public function render($request, \Throwable $exception)
            {
                throw $exception;
            }

            public function report(\Throwable $exception)
            {
            }

            protected function reportable(callable $callback): void
            {
            }

            // Mirrors Illuminate\Foundation\Exceptions\Handler so the overrides under
            // test can delegate to a parent, as they do against the real framework.
            protected function shouldReturnJson($request, \Throwable $e)
            {
                return $request->expectsJson();
            }

            protected function convertExceptionToArray(\Throwable $e)
            {
                return [
                    'message'   => $e->getMessage(),
                    'exception' => get_class($e),
                    'file'      => $e->getFile(),
                    'line'      => $e->getLine(),
                    'trace'     => [],
                ];
            }

            protected function isHttpException(\Throwable $e)
            {
                return $e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
            }
        }
    }
}

namespace Fleetbase\Exceptions {
    if (!function_exists(__NAMESPACE__ . '\logger')) {
        function logger()
        {
            return app('log');
        }
    }
}

namespace {
    use Fleetbase\Exceptions\FleetbaseRequestValidationException;
    use Fleetbase\Exceptions\Handler;
    use Fleetbase\Models\User;
    use Illuminate\Auth\AuthenticationException;
    use Illuminate\Database\Eloquent\ModelNotFoundException;
    use Illuminate\Database\QueryException;
    use Illuminate\Http\Exceptions\ThrottleRequestsException;
    use Illuminate\Http\Request;
    use Illuminate\Session\TokenMismatchException;
    use Illuminate\Support\Facades\Facade;
    use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
    use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

    class TestableExceptionHandler extends Handler
    {
        public array $reportableCallbacks = [];

        public function exposeUnauthenticated(Request $request, AuthenticationException $exception)
        {
            return $this->unauthenticated($request, $exception);
        }

        protected function reportable(callable $callback): void
        {
            $this->reportableCallbacks[] = $callback;
        }
    }

    function exception_handler_subject(): Handler
    {
        bind_test_container();
        Facade::clearResolvedInstances();

        return new Handler(app());
    }

    afterEach(function () {
        Facade::clearResolvedInstances();
    });

    it('returns stable json error contracts for manually handled framework exceptions', function (Throwable $exception, array $expectedErrors, int $expectedStatus) {
        $handler = exception_handler_subject();
        $request = Request::create('/int/v1/reports', 'GET');

        $response = $handler->render($request, $exception);

        expect($response->getStatusCode())->toBe($expectedStatus)
            ->and($response->getData(true))->toBe([
                'errors' => $expectedErrors,
            ]);
    })->with([
        'token mismatch'         => [new TokenMismatchException(), ['Invalid XSRF token sent with request.'], 419],
        'throttled request'      => [new ThrottleRequestsException('Slow down'), ['Too many requests.'], 429],
        'authentication failure' => [new AuthenticationException(), ['Unauthenticated.'], 401],
        'http not found'         => [new NotFoundHttpException(), ['There is nothing to see here.'], 404],
    ]);

    it('keeps the retry-after and rate limit headers on a throttled response', function () {
        $handler   = exception_handler_subject();
        $exception = new ThrottleRequestsException('Too Many Attempts.', null, [
            'Retry-After'           => 42,
            'X-RateLimit-Limit'     => 120,
            'X-RateLimit-Remaining' => 0,
        ]);

        $response = $handler->render(Request::create('/v1/orders', 'POST'), $exception);

        expect($response->getStatusCode())->toBe(429)
            ->and($response->headers->get('Retry-After'))->toBe('42')
            ->and($response->headers->get('X-RateLimit-Limit'))->toBe('120')
            ->and($response->headers->get('X-RateLimit-Remaining'))->toBe('0');
    });

    it('returns a resource-specific model not found json response when the model is known', function () {
        $handler   = exception_handler_subject();
        $exception = (new ModelNotFoundException())->setModel(User::class);

        $response = $handler->render(Request::create('/int/v1/users/user-1', 'GET'), $exception);

        expect($response->getStatusCode())->toBe(404)
            ->and($response->getData(true))->toBe([
                'errors' => ['User not found.'],
            ]);
    });

    it('returns a generic model not found json response when the missing model is unknown', function () {
        $handler = exception_handler_subject();

        $response = $handler->render(Request::create('/int/v1/unknown', 'GET'), new ModelNotFoundException());

        expect($response->getStatusCode())->toBe(404)
            ->and($response->getData(true))->toBe([
                'errors' => ['Requested resource not found.'],
            ]);
    });

    it('returns validation errors from Fleetbase request validation exceptions', function () {
        $handler = exception_handler_subject();

        $response = $handler->render(
            Request::create('/int/v1/reports/validate-query', 'POST'),
            new FleetbaseRequestValidationException(['columns.0 is required', 'filters must be an array'])
        );

        expect($response->getStatusCode())->toBe(400)
            ->and($response->getData(true))->toBe([
                'errors' => ['columns.0 is required', 'filters must be an array'],
            ]);
    });

    it('registers a reportable exception callback for external monitoring', function () {
        bind_test_container();
        Facade::clearResolvedInstances();

        $handler   = new TestableExceptionHandler(app());
        $exception = new RuntimeException('Report me');

        $handler->register();
        ($handler->reportableCallbacks[0])($exception);

        expect($handler->reportableCallbacks)->toHaveCount(1)
            ->and($handler->reportableCallbacks[0])->toBeCallable();
    });

    it('returns the stable unauthenticated json response from the framework hook', function () {
        bind_test_container();
        Facade::clearResolvedInstances();

        $handler = new TestableExceptionHandler(app());

        $response = $handler->exposeUnauthenticated(
            Request::create('/int/v1/users', 'GET'),
            new AuthenticationException()
        );

        expect($response->getStatusCode())->toBe(401)
            ->and($response->getData(true))->toBe([
                'errors' => ['Unauthenticated.'],
            ]);
    });

    it('logs cloudwatch-safe exception payloads before delegating reports', function () {
        $handler   = exception_handler_subject();
        $exception = new RuntimeException('Webhook failed', 500);

        $handler->report($exception);

        $entries = app('log')->entries;
        $payload = json_decode($entries[0][1], true);

        expect($entries)->toHaveCount(1)
            ->and($entries[0][0])->toBe('error')
            ->and($payload)->toMatchArray([
                'message' => 'Webhook failed',
                'code'    => 500,
                'file'    => $exception->getFile(),
                'line'    => $exception->getLine(),
            ]);
    });

    it('delegates unknown exceptions to the framework renderer', function () {
        $handler   = exception_handler_subject();
        $exception = new RuntimeException('Unexpected failure');

        expect(fn () => $handler->render(Request::create('/int/v1/test', 'GET'), $exception))
            ->toThrow(RuntimeException::class, 'Unexpected failure');
    });

    it('formats exceptions for CloudWatch without leaking the full throwable object', function () {
        $handler   = exception_handler_subject();
        $exception = new RuntimeException('Export failed', 503);

        $payload = json_decode($handler->getCloudwatchLoggableException($exception), true);

        expect($payload)->toMatchArray([
            'message' => 'Export failed',
            'code'    => 503,
            'file'    => $exception->getFile(),
            'line'    => $exception->getLine(),
        ]);
    });

    it('falls back to exception messages when CloudWatch json encoding cannot represent the message', function () {
        $handler   = exception_handler_subject();
        $exception = new RuntimeException("\xB1\x31");

        expect($handler->getCloudwatchLoggableException($exception))->toBe("\xB1\x31");
    });

    it('forces json error responses when debugging is off so API clients never receive html', function () {
        bind_test_container(['app.debug' => false]);
        Facade::clearResolvedInstances();
        $handler = new Handler(app());
        $method  = new ReflectionMethod($handler, 'shouldReturnJson');
        $method->setAccessible(true);

        // A browser-shaped request: no Accept: application/json, no XHR header. Laravel
        // would render the HTML error page for this; the override must not.
        $request = Request::create('/v1/orders', 'GET');

        expect($method->invoke($handler, $request, new RuntimeException('boom')))->toBeTrue();
    });

    it('defers to the framework content negotiation while debugging is on', function () {
        bind_test_container(['app.debug' => true]);
        Facade::clearResolvedInstances();
        $handler = new Handler(app());
        $method  = new ReflectionMethod($handler, 'shouldReturnJson');
        $method->setAccessible(true);

        $htmlRequest = Request::create('/v1/orders', 'GET');
        $jsonRequest = Request::create('/v1/orders', 'GET', server: ['HTTP_ACCEPT' => 'application/json']);

        expect($method->invoke($handler, $htmlRequest, new RuntimeException('boom')))->toBeFalse()
            ->and($method->invoke($handler, $jsonRequest, new RuntimeException('boom')))->toBeTrue();
    });

    it('withholds paths and stack frames from error payloads when debugging is off', function () {
        bind_test_container(['app.debug' => false]);
        Facade::clearResolvedInstances();
        $handler = new Handler(app());
        $method  = new ReflectionMethod($handler, 'convertExceptionToArray');
        $method->setAccessible(true);

        $payload = $method->invoke($handler, new RuntimeException('Connection refused at /srv/app/secret.php'));

        expect($payload)->toBe(['errors' => ['Server Error']])
            ->and($payload)->not->toHaveKeys(['file', 'line', 'trace', 'exception']);
    });

    it('preserves http exception messages in the error envelope when debugging is off', function () {
        bind_test_container(['app.debug' => false]);
        Facade::clearResolvedInstances();
        $handler = new Handler(app());
        $method  = new ReflectionMethod($handler, 'convertExceptionToArray');
        $method->setAccessible(true);

        // A bare HttpExceptionInterface rather than a Symfony subclass: their constructors
        // emit implicit-nullable deprecations on newer PHP, and only the interface matters here.
        $exception = new class('The PUT method is not supported for route v1/orders.') extends RuntimeException implements HttpExceptionInterface {
            public function getStatusCode(): int
            {
                return 405;
            }

            public function getHeaders(): array
            {
                return [];
            }
        };

        $payload = $method->invoke($handler, $exception);

        expect($payload)->toBe(['errors' => ['The PUT method is not supported for route v1/orders.']]);
    });

    it('keeps the full framework payload while debugging is on', function () {
        bind_test_container(['app.debug' => true]);
        Facade::clearResolvedInstances();
        $handler = new Handler(app());
        $method  = new ReflectionMethod($handler, 'convertExceptionToArray');
        $method->setAccessible(true);

        $payload = $method->invoke($handler, new RuntimeException('Unexpected failure'));

        expect($payload)->toHaveKeys(['message', 'exception', 'file', 'line', 'trace'])
            ->and($payload['message'])->toBe('Unexpected failure');
    });

    it('keeps a default manual error response for explicitly invoked fallback handling', function () {
        $handler = exception_handler_subject();
        $method  = new ReflectionMethod($handler, 'manuallyHandleException');
        $method->setAccessible(true);

        $response = $method->invoke($handler, new RuntimeException('Manually handled failure'));

        expect($response->getStatusCode())->toBe(400)
            ->and($response->getData(true))->toBe([
                'errors' => ['Manually handled failure'],
            ]);
    });

    // What a Galera node (or a MySQL deadlock) throws; dispatch-fleetbase #84.
    function handler_write_conflict(string $message = 'SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction', string $sqlState = '40001'): QueryException
    {
        $pdo = new PDOException($message);
        (new ReflectionProperty(PDOException::class, 'code'))->setValue($pdo, $sqlState);

        return new QueryException('mysql', 'update `orders` set `status` = ? where `uuid` = ?', ['dispatched', 'secret-uuid'], $pdo);
    }

    it('answers a write conflict with a retryable 503 and no sql', function (Throwable $exception) {
        $handler = exception_handler_subject();

        $response = $handler->render(Request::create('/v1/orders/order_1', 'PUT'), $exception);

        expect($response->getStatusCode())->toBe(503)
            ->and($response->headers->get('Retry-After'))->toBe('1')
            ->and($response->getData(true))->toBe([
                'errors' => ['The data was being changed by another request. Please retry.'],
            ]);
    })->with([
        'sqlstate 40001, error 1213' => fn () => handler_write_conflict(),
        'galera wsrep abort'         => fn () => handler_write_conflict('WSREP detected deadlock/conflict and aborted the transaction. Try restarting the transaction', 'HY000'),
        'lock wait timeout'          => fn () => handler_write_conflict('Lock wait timeout exceeded; try restarting transaction', 'HY000'),
        'wrapped by another error'   => fn () => new RuntimeException('Order update failed', 0, handler_write_conflict()),
    ]);

    it('keeps the 503 free of the statement and its bindings when debugging is on', function () {
        bind_test_container(['app.debug' => true]);
        Facade::clearResolvedInstances();
        $handler = new Handler(app());

        $response = $handler->render(Request::create('/v1/orders/order_1', 'PUT'), handler_write_conflict());

        expect($response->getStatusCode())->toBe(503)
            ->and($response->getContent())->not->toContain('update `orders`')
            ->and($response->getContent())->not->toContain('secret-uuid')
            ->and($response->getContent())->not->toContain('Deadlock');
    });

    it('leaves other database errors to the framework renderer', function () {
        $handler = exception_handler_subject();

        expect(fn () => $handler->render(Request::create('/v1/orders', 'POST'), handler_write_conflict("SQLSTATE[42S22]: Column not found: 1054 Unknown column 'x'", '42S22')))
            ->toThrow(QueryException::class);
    });
}
