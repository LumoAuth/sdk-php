<?php

declare(strict_types=1);

namespace LumoAuth\Symfony\Poppy;

use LumoAuth\Error\LumoAuthConfigError;
use LumoAuth\Error\LumoAuthError;
use LumoAuth\LumoAuth;
use LumoAuth\Resource\Poppy;
use LumoAuth\Resource\PoppyGuard;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerEvent;

/**
 * Verifies the request of every controller that carries #[RequirePoppySession].
 * It listens on `kernel.controller`, so the check runs before the arguments of
 * the action are resolved.
 *
 * The verification logic is in LumoAuth\Resource\PoppyGuard. This class only
 * reads the Symfony request and stores or relays the result.
 */
final class RequirePoppySessionListener
{
    private ?PoppyGuard $guard = null;

    /**
     * @param \Closure(): LumoAuth $lumo returns the client; it is called only for a protected controller
     * @param string|null $publicOrigin `lumoauth.poppy.public_origin`
     * @param LoggerInterface|null $logger where the cause of a failed verification call is logged
     *
     * @throws LumoAuthConfigError when a public origin is configured and it is malformed
     */
    public function __construct(private readonly \Closure $lumo, private readonly ?string $publicOrigin = null, private readonly ?LoggerInterface $logger = null)
    {
        if ($publicOrigin !== null && trim($publicOrigin) !== '') {
            PoppyGuard::publicOrigin($publicOrigin);
        }
    }

    public function onKernelController(ControllerEvent $event): void
    {
        $rules = $event->getAttributes(RequirePoppySession::class);
        if ($rules === []) {
            return;
        }
        /** @var RequirePoppySession $rule the attribute of the action comes after the attribute of the class */
        $rule = end($rules);
        $request = $event->getRequest();

        $guard = $this->guard();
        try {
            $who = $guard->verify(
                $request->getRealMethod(),
                // The full original path as the client sent it: not decoded, and with the base URL of the application.
                $request->getRequestUri(),
                self::protocolHeaders($request),
                $rule->requiredScope,
                $rule->resource,
                $rule->allowReplay,
            );
        } catch (LumoAuthError $e) {
            // The call to LumoAuth failed (out of reach, protocol switched off, or the
            // application's own call refused). Nothing of it is relayed.
            $this->logger?->warning('A request of a personal agent could not be verified: {error}', ['error' => $e->getMessage(), 'exception' => $e]);
            $response = new JsonResponse(PoppyGuard::UNAVAILABLE_BODY, PoppyGuard::UNAVAILABLE_STATUS, ['Cache-Control' => 'no-store']);
            $event->setController(static fn (): Response => $response);

            return;
        }
        if (!$who->active) {
            $response = PoppyRefusalResponse::from($who);
            $event->setController(static fn (): Response => $response);

            return;
        }
        $request->attributes->set(PoppyGuard::REQUEST_ATTRIBUTE, $who);
    }

    /** @throws LumoAuthConfigError when no public origin is configured */
    private function guard(): PoppyGuard
    {
        return $this->guard ??= ($this->lumo)()->poppy->guard($this->publicOrigin);
    }

    /**
     * Only the headers that the protocol reads leave the request.
     *
     * @return array<string, list<string|null>>
     */
    private static function protocolHeaders(Request $request): array
    {
        $headers = [];
        foreach (Poppy::FORWARDED_HEADERS as $name) {
            $headers[$name] = $request->headers->all($name);
        }

        return $headers;
    }
}
