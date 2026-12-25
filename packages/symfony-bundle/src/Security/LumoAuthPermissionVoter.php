<?php

declare(strict_types=1);

namespace LumoAuth\Symfony\Security;

use LumoAuth\Error\LumoAuthConfigError;
use LumoAuth\Error\LumoAuthError;
use LumoAuth\Http\UpstreamFailure;
use LumoAuth\LumoAuth;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\RequestStack;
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
 * LumoAuthUser, or the user identifier when `user_identifier_claim` is `sub`.
 *
 * Every vote is a request to LumoAuth. The voter keeps no answer, so a permission
 * that was revoked stops working at the next check.
 *
 * Only an answer that says `allowed: true` is a grant. When LumoAuth gave no decision
 * (it could not be reached, it refused the API key, or its answer could not be read),
 * the vote is a denial, and the cause is logged once at warning level. The voter also
 * records the failure on the request. LumoAuthUpstreamFailureListener reads the record
 * when access is denied, and the caller then gets 503 or 502 and not 403
 * (LumoAuth\Http\UpstreamFailure). A question outside a guard, such as `is_granted()`
 * in a template, just gets "no". A configuration error of the SDK is thrown.
 */
final class LumoAuthPermissionVoter extends Voter
{
    /** Request attribute: the failures of this request, as `array<string, UpstreamFailure>` keyed by the permission. */
    public const FAILURE_ATTRIBUTE = '_lumoauth_permission_failures';

    private const SLUG = '/^[a-z0-9][a-z0-9_-]*(\.[a-z0-9_*-]+)+$/';

    public function __construct(
        private readonly LumoAuth $lumo,
        private readonly string $identifierClaim = 'sub',
        private readonly ?LoggerInterface $logger = null,
        private readonly ?RequestStack $requestStack = null,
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
            $allowed = $this->lumo->permissions->checkDetailed($attribute, userId: $sub)['allowed'] ?? null;
            if (is_bool($allowed)) {
                return $allowed;
            }
            $failure = UpstreamFailure::unreadableAnswer();
        } catch (LumoAuthConfigError $e) {
            throw $e;
        } catch (LumoAuthError $e) {
            $failure = UpstreamFailure::fromError($e);
            if ($failure === null) {
                // LumoAuth does not know the person: a denial.
                return false;
            }
        }
        $this->logger?->warning('LumoAuth gave no decision for the permission {permission}: {reason}', ['permission' => $attribute, 'reason' => $failure->reason()]);
        $vote?->addReason('LumoAuth gave no decision for this permission.');
        foreach (array_filter([$this->requestStack?->getCurrentRequest(), $this->requestStack?->getMainRequest()]) as $request) {
            $failures = $request->attributes->get(self::FAILURE_ATTRIBUTE);
            $failures = is_array($failures) ? $failures : [];
            $failures[$attribute] = $failure;
            $request->attributes->set(self::FAILURE_ATTRIBUTE, $failures);
        }

        return false;
    }
}
