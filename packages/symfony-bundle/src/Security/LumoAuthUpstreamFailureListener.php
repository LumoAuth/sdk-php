<?php

declare(strict_types=1);

namespace LumoAuth\Symfony\Security;

use LumoAuth\Http\UpstreamFailure;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Answers a denied request with 503 or 502 when the denial has no decision of LumoAuth
 * behind it (sdk-contract/vectors/upstream-failure.json).
 *
 * LumoAuthPermissionVoter votes "no" when LumoAuth could not be asked, and it records
 * the failure on the request. Without this listener Symfony would answer 403, as if
 * the person lacked the permission. The listener runs before the firewall handles the
 * denial. It reads the record and answers:
 *
 * - 503 `temporarily_unavailable` when LumoAuth could not answer, with `Retry-After`
 *   when LumoAuth sent a whole number of seconds;
 * - 502 `server_error` when LumoAuth refused the application's API key or request,
 *   or when its answer could not be read.
 *
 * Both answers carry `Cache-Control: no-store` and a fixed text. They never hold
 * LumoAuth's message or status. A client that asks for HTML gets the error page of the
 * application for that status. Every other client gets a JSON body with `error`.
 *
 * A denial for another reason stays 403: when the denial names its attributes
 * (`#[IsGranted]`, `denyAccessUnlessGranted()`, `access_control`), the listener acts
 * only if one of them is a permission whose check failed.
 *
 * The bundle registers the listener together with the voter.
 */
final class LumoAuthUpstreamFailureListener
{
    /** Above the firewall's own exception listener, which has priority 1. */
    public const PRIORITY = 8;

    public function onKernelException(ExceptionEvent $event): void
    {
        $request = $event->getRequest();
        $failures = $request->attributes->get(LumoAuthPermissionVoter::FAILURE_ATTRIBUTE);
        if (!is_array($failures) || $failures === []) {
            return;
        }
        $failure = self::failureBehind($event->getThrowable(), $failures);
        if ($failure === null) {
            return;
        }
        if (self::asksForHtml($request)) {
            // The application renders its own error page for the status.
            $event->setThrowable(new HttpException($failure->status, $failure->description(), $event->getThrowable(), $failure->headers()));

            return;
        }
        $event->setResponse(new JsonResponse($failure->body(), $failure->status, $failure->headers()));
    }

    /**
     * The recorded failure that explains this denial, or null.
     *
     * @param array<array-key, mixed> $failures
     */
    private static function failureBehind(\Throwable $throwable, array $failures): ?UpstreamFailure
    {
        $failures = array_filter($failures, static fn (mixed $f): bool => $f instanceof UpstreamFailure);
        if ($failures === []) {
            return null;
        }
        for ($e = $throwable, $depth = 0; $e !== null && $depth < 10; $e = $e->getPrevious(), $depth++) {
            if ($e instanceof AccessDeniedException) {
                $attributes = array_filter($e->getAttributes(), 'is_string');
                if ($attributes === []) {
                    return reset($failures);
                }
                foreach ($attributes as $attribute) {
                    if (isset($failures[$attribute])) {
                        return $failures[$attribute];
                    }
                }

                return null;
            }
        }

        // #[IsGranted('documents.edit', statusCode: 403)] throws a plain HTTP exception.
        return $throwable instanceof HttpExceptionInterface && $throwable->getStatusCode() === 403 ? reset($failures) : null;
    }

    private static function asksForHtml(Request $request): bool
    {
        return $request->getRequestFormat(null) === 'html' || in_array('text/html', $request->getAcceptableContentTypes(), true);
    }
}
