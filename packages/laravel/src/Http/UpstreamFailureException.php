<?php

declare(strict_types=1);

namespace LumoAuth\Laravel\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use LumoAuth\Http\UpstreamFailure;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The `lumoauth.permission` middleware asked LumoAuth and got no decision
 * (sdk-contract/vectors/upstream-failure.json). The request does not pass:
 *
 * - status 503, code `temporarily_unavailable`: LumoAuth could not answer. The
 *   `Retry-After` header is set when LumoAuth sent a whole number of seconds.
 * - status 502, code `server_error`: LumoAuth refused the application's API key or
 *   request, or its answer could not be read. The caller cannot repair this.
 *
 * The answer carries `Cache-Control: no-store` and a fixed text. It never holds
 * LumoAuth's message or status, and the exception does not carry LumoAuth's error.
 * The middleware writes the cause to the log.
 *
 * Laravel calls render(). A client that asks for HTML gets the error page of the
 * application for the status (`errors/503.blade.php`). Every other client gets a JSON
 * body with `error` and `error_description`.
 */
final class UpstreamFailureException extends HttpException
{
    public function __construct(public readonly UpstreamFailure $failure)
    {
        parent::__construct($failure->status, $failure->description(), null, $failure->headers());
    }

    /** @return JsonResponse|false false lets Laravel render its error page for the status */
    public function render(Request $request): JsonResponse|false
    {
        if ($request->getRequestFormat(null) === 'html' || in_array('text/html', $request->getAcceptableContentTypes(), true)) {
            return false;
        }

        return new JsonResponse($this->failure->body(), $this->failure->status, $this->failure->headers());
    }
}
