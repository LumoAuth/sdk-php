<?php

declare(strict_types=1);

namespace LumoAuth\Symfony\Poppy;

use LumoAuth\Resource\PoppyResponse;
use LumoAuth\Resource\PoppyVerification;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/**
 * The response that the personal agent must get for a refused request, as a
 * Symfony response: the status, every header and the body that LumoAuth gave.
 *
 *     $who = $lumo->poppy->guard($publicOrigin)->verify(…);
 *     if (!$who->active) {
 *         return PoppyRefusalResponse::from($who);
 *     }
 *
 * Symfony adds defaults to an ordinary Response: `private` in `Cache-Control`, and
 * a `Content-Type` for a response without a body. This class adds neither. Symfony
 * still sets the `Date` header.
 */
final class PoppyRefusalResponse extends Response
{
    public function __construct(PoppyResponse $refusal)
    {
        parent::__construct($refusal->content(), $refusal->status);

        $headers = $refusal->relayHeaders();
        $this->headers = new class($headers) extends ResponseHeaderBag {
            protected function computeCacheControlValue(): string
            {
                // The header as LumoAuth gave it. The parent class would add "private".
                return $this->headers['cache-control'][0] ?? '';
            }
        };
        if (!in_array('cache-control', array_map('strtolower', array_keys($headers)), true)) {
            $this->headers->remove('Cache-Control');
        }
    }

    /** @throws \LogicException when the request was verified: there is nothing to relay */
    public static function from(PoppyVerification $verification): self
    {
        if ($verification->response === null) {
            throw new \LogicException('The request was verified, so there is no refusal to relay.');
        }

        return new self($verification->response);
    }

    public function prepare(Request $request): static
    {
        $hadContentType = $this->headers->has('Content-Type');
        parent::prepare($request);
        if (!$hadContentType) {
            // A response without a body has no Content-Type.
            $this->headers->remove('Content-Type');
        }

        return $this;
    }

    public function sendHeaders(?int $statusCode = null): static
    {
        parent::sendHeaders($statusCode);
        if (($statusCode === null || $statusCode >= 200) && !$this->headers->has('Content-Type')) {
            PoppyResponse::flushHeadersWithoutDefaultContentType();
        }

        return $this;
    }
}
