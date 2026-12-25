<?php

declare(strict_types=1);

namespace LumoAuth\Symfony\Security;

use LumoAuth\Resource\AccessTokenCheck;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

/**
 * Entry point for an API firewall: a request without an access token gets 401 with
 * `WWW-Authenticate: Bearer realm="api"` (RFC 6750 section 3). A refused token gets
 * its 401 from the access-token authenticator, with `error="invalid_token"`.
 *
 *     security:
 *         firewalls:
 *             api:
 *                 entry_point: LumoAuth\Symfony\Security\LumoAuthEntryPoint
 */
final class LumoAuthEntryPoint implements AuthenticationEntryPointInterface
{
    /** @param string|null $resourceMetadata the address of the protected resource metadata of the API (RFC 9728): `lumoauth.resource_metadata` */
    public function __construct(private readonly string $realm = 'api', private readonly ?string $resourceMetadata = null)
    {
    }

    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        return new JsonResponse(
            ['error' => 'unauthorized', 'error_description' => 'A bearer access token is required.'],
            Response::HTTP_UNAUTHORIZED,
            ['WWW-Authenticate' => AccessTokenCheck::challenge(null, null, $this->realm, resourceMetadata: $this->resourceMetadata)],
        );
    }
}
