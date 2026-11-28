<?php

declare(strict_types=1);

namespace LumoAuth\Symfony\Security;

use LumoAuth\Error\LumoAuthError;
use LumoAuth\LumoAuth;
use Psr\Log\LoggerInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Votes on LumoAuth permissions: `#[IsGranted('documents.edit')]`,
 * `$this->isGranted('documents.edit')`, `is_granted('documents.edit')`.
 *
 * It votes on an attribute that has the form of a LumoAuth permission slug (lower
 * case, at least one dot, such as `documents.edit`) and no subject; it abstains on
 * anything else (roles, your own voters' attributes, checks with a subject). It asks
 * LumoAuth, with the configured API key, whether the signed-in person holds the
 * permission: the key needs the `authz:check` scope. The person is the `sub` of a
 * LumoAuthUser, or the user identifier when `user_identifier_claim` is `sub`. When
 * LumoAuth cannot be asked, the vote is a denial (fail closed) and the cause is logged.
 */
final class LumoAuthPermissionVoter extends Voter
{
    private const SLUG = '/^[a-z0-9][a-z0-9_-]*(\.[a-z0-9_*-]+)+$/';

    public function __construct(
        private readonly LumoAuth $lumo,
        private readonly string $identifierClaim = 'sub',
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return $subject === null && preg_match(self::SLUG, $attribute) === 1;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();
        if ($user instanceof LumoAuthUser) {
            $sub = $user->getSub();
        } elseif ($user !== null && $this->identifierClaim === 'sub') {
            $sub = $user->getUserIdentifier();
        } else {
            // The user identifier is not the LumoAuth user ID: nothing to ask about.
            return false;
        }
        try {
            return $this->lumo->permissions->check($attribute, userId: $sub);
        } catch (LumoAuthError $e) {
            $this->logger?->warning('LumoAuth permission check failed: {error}', ['error' => $e->getMessage(), 'exception' => $e]);

            return false;
        }
    }
}
