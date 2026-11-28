<?php

declare(strict_types=1);

namespace LumoAuth\Laravel\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use LumoAuth\Error\LumoAuthConfigError;
use LumoAuth\Error\LumoAuthError;
use LumoAuth\Error\LumoAuthValidationError;
use LumoAuth\Laravel\Http\PoppyRefusalResponse;
use LumoAuth\LumoAuth;
use LumoAuth\Resource\Poppy;
use LumoAuth\Resource\PoppyGuard;
use LumoAuth\Resource\PoppyVerification;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware for the routes that personal agents call (Personal Agent
 * Protocol). It asks LumoAuth to verify the `Poppy-Session` header of the request.
 *
 *     Route::get('/api/catalog', …)->middleware('lumoauth.poppy');
 *     Route::get('/api/orders', …)->middleware('lumoauth.poppy:orders:read');
 *     Route::post('/mcp', …)->middleware(RequirePoppySession::using('orders:write', resource: 'https://mcp.shop.example.com/mcp'));
 *
 * - Verified: the request continues. Read the result with
 *   `RequirePoppySession::verification($request)`.
 * - Refused: the route does not run. The personal agent gets the response that
 *   LumoAuth gave, unchanged.
 * - LumoAuth is unreachable, the protocol is switched off (404), or LumoAuth rejects
 *   your application: the route does not run, the personal agent gets 503
 *   `temporarily_unavailable` with `Cache-Control: no-store`, and the cause is logged.
 *   Nothing of LumoAuth's answer is relayed.
 *
 * Parameters: every parameter is a required scope, except `resource=<identifier>`
 * and `allow_replay`. Separate them with commas. The public origin comes from
 * `lumoauth.poppy.public_origin`.
 *
 * The verification logic is in LumoAuth\Resource\PoppyGuard. This class only reads
 * the Laravel request and stores or relays the result.
 */
final class RequirePoppySession
{
    private readonly PoppyGuard $guard;

    /**
     * @param string|null $publicOrigin `lumoauth.poppy.public_origin`: the address that personal agents call
     * @param LoggerInterface|null $logger where the cause of a failed verification call is logged
     *
     * @throws LumoAuthConfigError when the public origin is missing or malformed
     */
    public function __construct(LumoAuth $lumo, ?string $publicOrigin = null, private readonly ?LoggerInterface $logger = null)
    {
        $this->guard = $lumo->poppy->guard($publicOrigin);
    }

    /**
     * The middleware with its parameters, for `->middleware(…)`.
     *
     * @param string|list<string>|null $requiredScope the scopes that the operation needs
     * @param string|null $resource the resource identifier of your service, when it takes only tokens issued for it
     * @param bool $allowReplay true accepts a Session JWT that was verified before
     *
     * @throws LumoAuthValidationError when a value contains a comma, which separates middleware parameters
     */
    public static function using(string|array|null $requiredScope = null, ?string $resource = null, bool $allowReplay = false): string
    {
        $parameters = [];
        foreach ((array) $requiredScope as $scope) {
            foreach (preg_split('/\s+/', (string) $scope, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $one) {
                $parameters[] = $one;
            }
        }
        if ($resource !== null && $resource !== '') {
            $parameters[] = 'resource=' . $resource;
        }
        foreach ($parameters as $parameter) {
            if (str_contains($parameter, ',')) {
                throw new LumoAuthValidationError('A scope or a resource with a comma cannot be a middleware parameter.');
            }
        }
        if ($allowReplay) {
            $parameters[] = 'allow_replay';
        }

        return $parameters === [] ? self::class : self::class . ':' . implode(',', $parameters);
    }

    /**
     * The options that the middleware parameters of a route give.
     *
     * @param array<array-key, string> $parameters
     *
     * @return array{requiredScope: list<string>, resource: ?string, allowReplay: bool}
     */
    public static function options(array $parameters): array
    {
        $options = ['requiredScope' => [], 'resource' => null, 'allowReplay' => false];
        foreach ($parameters as $parameter) {
            $parameter = trim($parameter);
            if ($parameter === 'allow_replay') {
                $options['allowReplay'] = true;
            } elseif (str_starts_with($parameter, 'resource=')) {
                $options['resource'] = substr($parameter, 9);
            } elseif ($parameter !== '') {
                $options['requiredScope'][] = $parameter;
            }
        }

        return $options;
    }

    /** The result of the verification, or null when the middleware did not run for this request. */
    public static function verification(Request $request): ?PoppyVerification
    {
        $who = $request->attributes->get(PoppyGuard::REQUEST_ATTRIBUTE);

        return $who instanceof PoppyVerification ? $who : null;
    }

    public function handle(Request $request, Closure $next, string ...$parameters): Response
    {
        $options = self::options($parameters);
        $headers = [];
        foreach (Poppy::FORWARDED_HEADERS as $name) {
            // Only the headers that the protocol reads leave the request.
            $headers[$name] = $request->headers->all($name);
        }

        try {
            $who = $this->guard->verify(
                $request->getRealMethod(),
                // The full original path as the client sent it: not decoded, and with any prefix of the application.
                $request->getRequestUri(),
                $headers,
                $options['requiredScope'],
                $options['resource'],
                $options['allowReplay'],
            );
        } catch (LumoAuthError $e) {
            // The call to LumoAuth failed (out of reach, protocol switched off, or the
            // application's own call refused). Nothing of it is relayed.
            $this->logger?->warning('A request of a personal agent could not be verified: ' . $e->getMessage(), ['exception' => $e]);

            return new JsonResponse(PoppyGuard::UNAVAILABLE_BODY, PoppyGuard::UNAVAILABLE_STATUS, ['Cache-Control' => 'no-store']);
        }
        if (!$who->active) {
            return PoppyRefusalResponse::from($who);
        }
        $request->attributes->set(PoppyGuard::REQUEST_ATTRIBUTE, $who);

        return $next($request);
    }
}
