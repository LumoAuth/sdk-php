<?php

declare(strict_types=1);

namespace LumoAuth\Symfony\Security;

use LumoAuth\Error\LumoAuthTokenError;
use LumoAuth\Resource\AccessTokenCheck;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authentication\AuthenticationFailureHandlerInterface;

/**
 * Answers a request whose access token was refused, by the rules of RFC 6750 and RFC 9449:
 *
 * - a refused token: 401 with `WWW-Authenticate: Bearer … error="invalid_token"`, and the
 *   `DPoP` scheme for a DPoP-bound token
 * - a missing required scope: 403 with `error="insufficient_scope"` and the scope list
 *
 * The answer never says which check failed, and never holds the token.
 *
 *     access_token:
 *         token_handler: LumoAuth\Symfony\Security\LumoAuthAccessTokenHandler
 *         failure_handler: LumoAuth\Symfony\Security\LumoAuthAuthenticationFailureHandler
 *
 * Without it Symfony answers every refusal with 401 and the Bearer scheme. The token is
 * refused in both cases.
 */
final class LumoAuthAuthenticationFailureHandler implements AuthenticationFailureHandlerInterface
{
    public function __construct(private readonly LumoAuthAccessTokenHandler $handler, private readonly string $realm = 'api')
    {
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        $cause = $exception->getPrevious();
        if (!$cause instanceof LumoAuthTokenError) {
            // Not a verdict of the token handler (no token, or no usable identifier): the plain refusal.
            $cause = new LumoAuthTokenError(AccessTokenCheck::NOT_ACCEPTED, 'TOKEN_INVALID', AccessTokenCheck::credential($request->headers->get('Authorization'))[0]);
        }
        $refusal = $this->handler->refusal($cause, $this->realm);

        return new JsonResponse($refusal['body'], $refusal['status'], $refusal['headers']);
    }
}
