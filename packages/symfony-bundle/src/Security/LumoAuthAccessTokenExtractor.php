<?php

declare(strict_types=1);

namespace LumoAuth\Symfony\Security;

use LumoAuth\Resource\AccessTokenCheck;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\AccessToken\AccessTokenExtractorInterface;

/**
 * Reads the access token of `Authorization: Bearer …` and of `Authorization: DPoP …`
 * (RFC 9449). Symfony's `header` extractor reads the Bearer scheme only, so a client
 * that sends a DPoP-bound token needs this extractor:
 *
 *     access_token:
 *         token_handler: LumoAuth\Symfony\Security\LumoAuthAccessTokenHandler
 *         token_extractors: LumoAuth\Symfony\Security\LumoAuthAccessTokenExtractor
 *
 * A token in the query string or in a form body is never read.
 */
final class LumoAuthAccessTokenExtractor implements AccessTokenExtractorInterface
{
    public function extractAccessToken(Request $request): ?string
    {
        return AccessTokenCheck::credential($request->headers->get('Authorization'))[1];
    }
}
