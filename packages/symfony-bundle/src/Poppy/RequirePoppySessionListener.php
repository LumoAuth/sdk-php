<?php

declare(strict_types=1);

namespace LumoAuth\Symfony\Poppy;

use LumoAuth\Error\LumoAuthConfigError;
use LumoAuth\LumoAuth;
use LumoAuth\Resource\Poppy;
use LumoAuth\Resource\PoppyGuard;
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
     *
     * @throws LumoAuthConfigError when a public origin is configured and it is malformed
     */
    public function __construct(private readonly \Closure $lumo, private readonly ?string $publicOrigin = null)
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

        // An SDK error is not caught here: Symfony answers 500, and nothing is relayed.
        $who = $this->guard()->verify(
            $request->getRealMethod(),
            // The full original path as the client sent it: not decoded, and with the base URL of the application.
            $request->getRequestUri(),
            self::protocolHeaders($request),
            $rule->requiredScope,
            $rule->resource,
            $rule->allowReplay,
        );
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
