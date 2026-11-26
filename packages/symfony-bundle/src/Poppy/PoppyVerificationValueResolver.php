<?php

declare(strict_types=1);

namespace LumoAuth\Symfony\Poppy;

use LumoAuth\Resource\PoppyGuard;
use LumoAuth\Resource\PoppyVerification;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;

/**
 * Lets an action take the result of #[RequirePoppySession] as an argument:
 *
 *     public function orders(PoppyVerification $who): Response
 */
final class PoppyVerificationValueResolver implements ValueResolverInterface
{
    /** @return iterable<PoppyVerification> */
    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        if ($argument->getType() !== PoppyVerification::class) {
            return [];
        }
        $who = $request->attributes->get(PoppyGuard::REQUEST_ATTRIBUTE);

        return $who instanceof PoppyVerification ? [$who] : [];
    }
}
