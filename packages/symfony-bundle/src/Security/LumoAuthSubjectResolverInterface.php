<?php

declare(strict_types=1);

namespace LumoAuth\Symfony\Security;

use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Finds the LumoAuth user ID of a user of your application. LumoAuthPermissionVoter
 * needs it for a user that does not come from a LumoAuth access token. Name the service
 * in `lumoauth.subject_resolver`.
 *
 *     final class LumoAuthSubject implements LumoAuthSubjectResolverInterface
 *     {
 *         public function subjectOf(UserInterface $user): ?string
 *         {
 *             return $user instanceof User ? $user->getLumoAuthSub() : null;
 *         }
 *     }
 */
interface LumoAuthSubjectResolverInterface
{
    /**
     * The LumoAuth user ID of $user (the `sub` of the user's LumoAuth tokens), or null when
     * there is none. Never return a user name, an e-mail address or an ID of your application.
     */
    public function subjectOf(UserInterface $user): ?string;
}
