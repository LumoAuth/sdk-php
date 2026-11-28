<?php

declare(strict_types=1);

namespace LumoAuth\Symfony\Poppy;

/**
 * Marks a controller or an action that personal agents call (Personal Agent
 * Protocol). Before the action runs, the bundle asks LumoAuth to verify the
 * `Poppy-Session` header of the request.
 *
 *     #[RequirePoppySession('orders:read')]
 *     public function orders(PoppyVerification $who): Response
 *
 * - Verified: the action runs. It gets the result as a `PoppyVerification`
 *   argument, or from the request attribute `PoppyGuard::REQUEST_ATTRIBUTE`.
 * - Refused: the action does not run. The personal agent gets the response that
 *   LumoAuth gave, unchanged.
 * - LumoAuth is unreachable, the protocol is switched off (404), or LumoAuth rejects
 *   your application: the action does not run, the personal agent gets 503
 *   `temporarily_unavailable` with `Cache-Control: no-store`, and the cause is logged
 *   (service `logger`). Nothing of LumoAuth's answer is relayed.
 *
 * An attribute on an action replaces the attribute on its class. The bundle needs
 * `lumoauth.poppy.public_origin`.
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD)]
final class RequirePoppySession
{
    /**
     * @param string|list<string>|null $requiredScope the scopes that the operation needs; null for a signed-out operation
     * @param string|null $resource the resource identifier of your service, when it takes only tokens issued for it
     * @param bool $allowReplay true accepts a Session JWT that was verified before
     */
    public function __construct(
        public readonly string|array|null $requiredScope = null,
        public readonly ?string $resource = null,
        public readonly bool $allowReplay = false,
    ) {
    }
}
