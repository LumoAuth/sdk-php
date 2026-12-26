<?php

declare(strict_types=1);

namespace LumoAuth\Symfony;

use LumoAuth\LumoAuth;
use LumoAuth\Symfony\Poppy\PoppyVerificationValueResolver;
use LumoAuth\Symfony\Poppy\RequirePoppySessionListener;
use LumoAuth\Symfony\Security\LumoAuthAccessTokenExtractor;
use LumoAuth\Symfony\Security\LumoAuthAccessTokenHandler;
use LumoAuth\Symfony\Security\LumoAuthAuthenticationFailureHandler;
use LumoAuth\Symfony\Security\LumoAuthEntryPoint;
use LumoAuth\Symfony\Security\LumoAuthUpstreamFailureListener;
use LumoAuth\Symfony\Security\LumoAuthPermissionVoter;
use LumoAuth\Symfony\Security\LumoAuthUserProvider;
use LumoAuth\Verify\Psr6KeySetStore;
use LumoAuth\Verify\Psr6ReplayCache;
use Psr\Http\Client\ClientInterface;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service_closure;

/**
 * # config/packages/lumoauth.yaml
 * lumoauth:
 *     url: '%env(LUMOAUTH_URL)%'
 *     org_id: '%env(LUMOAUTH_ORG_ID)%'
 *     api_key: '%env(LUMOAUTH_API_KEY)%'
 *
 * An organization with a custom domain sets `custom_domain: 'auth.acme.com'`
 * instead of `url` and `org_id`.
 *
 * Then autowire `LumoAuth\LumoAuth` anywhere. To accept LumoAuth access tokens in
 * your API, also set `audience` (or LUMOAUTH_AUDIENCE) to the Resource URI of the API:
 *
 * # config/packages/security.yaml
 * security:
 *     providers:
 *         lumoauth: { id: LumoAuth\Symfony\Security\LumoAuthUserProvider }
 *     firewalls:
 *         api:
 *             pattern: ^/api
 *             stateless: true
 *             provider: lumoauth
 *             entry_point: LumoAuth\Symfony\Security\LumoAuthEntryPoint
 *             access_token:
 *                 token_handler: LumoAuth\Symfony\Security\LumoAuthAccessTokenHandler
 *                 token_extractors: LumoAuth\Symfony\Security\LumoAuthAccessTokenExtractor
 *                 failure_handler: LumoAuth\Symfony\Security\LumoAuthAuthenticationFailureHandler
 *
 * Then `#[IsGranted('documents.edit')]` asks LumoAuth (LumoAuthPermissionVoter).
 *
 * To protect the routes that personal agents call (Personal Agent Protocol), also
 * set the credentials of a confidential application and the public origin, and
 * put #[RequirePoppySession] on the controller or the action:
 *
 * lumoauth:
 *     client_id: '%env(LUMOAUTH_CLIENT_ID)%'
 *     client_secret: '%env(LUMOAUTH_CLIENT_SECRET)%'
 *     poppy:
 *         public_origin: 'https://shop.example.com'
 */
final class LumoAuthBundle extends AbstractBundle
{
    /** The root key of the configuration. Without it, Symfony derives `lumo_auth` from the class name. */
    protected string $extensionAlias = 'lumoauth';

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->scalarNode('url')->defaultValue('%env(default:lumoauth.default_url:LUMOAUTH_URL)%')->info('LumoAuth instance URL')->end()
                ->scalarNode('org_id')->defaultValue('%env(default::LUMOAUTH_ORG_ID)%')->info('Organization slug for org-scoped calls; not needed with custom_domain')->end()
                ->scalarNode('custom_domain')->defaultValue('%env(default::LUMOAUTH_CUSTOM_DOMAIN)%')->info('The custom domain of the organization, such as auth.acme.com. It replaces url, and no path carries /orgs/{orgId}')->end()
                ->scalarNode('api_key')->defaultValue('%env(default::LUMOAUTH_API_KEY)%')->info('Organization API key (sent as X-API-Key)')->end()
                ->scalarNode('http_client')->defaultNull()->info('Service id of a PSR-18 client; discovered when null. A Symfony client gets max_redirects: 0 on every request')->end()
                ->scalarNode('user_identifier_claim')->defaultValue('sub')->info('userinfo claim used as the Symfony user identifier')->end()
                ->scalarNode('audience')->defaultValue('%env(default::LUMOAUTH_AUDIENCE)%')->info('The Resource URI of your API, such as https://api.example.com. The access token handler needs it: it accepts only a token whose aud contains this value, and it throws LumoAuthConfigError without it. An application that uses only the API client does not need it')->end()
                ->arrayNode('required_scopes')->scalarPrototype()->end()->info('Scopes that every request to the access token handler must carry')->end()
                ->booleanNode('require_dpop')->defaultFalse()->info('Refuse every access token that is not DPoP-bound')->end()
                ->scalarNode('public_origin')->defaultNull()->info('The public origin of your API, such as https://api.example.com, when the application sits behind a proxy. The address in a DPoP proof is compared with this origin and the request path')->end()
                ->scalarNode('resource_metadata')->defaultNull()->info('The address where your API serves its protected resource metadata (RFC 9728), such as https://api.example.com/.well-known/oauth-protected-resource. The failure handler writes it into every 401 challenge as resource_metadata')->end()
                ->scalarNode('key_cache')->defaultValue('cache.app')->info('Service id of a PSR-6 cache pool that keeps the organization\'s signing keys and the used DPoP proofs between requests; used when the service exists, null turns it off')->end()
                ->booleanNode('permission_voter')->defaultTrue()->info('Register the voter that asks LumoAuth about permission attributes such as documents.edit')->end()
                ->scalarNode('subject_resolver')->defaultNull()->info('Service id of a LumoAuthSubjectResolverInterface: it gives the LumoAuth user ID of a user that does not come from a LumoAuth access token. Without it the voter grants such a user nothing')->end()
                ->scalarNode('client_id')->defaultValue('%env(default::LUMOAUTH_CLIENT_ID)%')->info('Client ID of a confidential application whose allowed scopes include poppy:verify')->end()
                ->scalarNode('client_secret')->defaultValue('%env(default::LUMOAUTH_CLIENT_SECRET)%')->info('Client secret of that application')->end()
                ->arrayNode('poppy')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('public_origin')->defaultValue('%env(default::LUMOAUTH_POPPY_PUBLIC_ORIGIN)%')->info('The address that personal agents call, such as https://shop.example.com. Required for #[RequirePoppySession]')->end()
                    ->end()
                ->end()
            ->end();
    }

    public function build(ContainerBuilder $container): void
    {
        parent::build($container);
        $container->addCompilerPass(new class () implements CompilerPassInterface {
            public function process(ContainerBuilder $container): void
            {
                $id = $container->hasParameter('lumoauth.key_cache') ? $container->getParameter('lumoauth.key_cache') : null;
                if (!is_string($id) || $id === '' || !$container->has($id) || !$container->hasDefinition(LumoAuthAccessTokenHandler::class)) {
                    return;
                }
                $container->getDefinition(LumoAuthAccessTokenHandler::class)
                    ->setArgument('$keyStore', new Definition(Psr6KeySetStore::class, [new Reference($id)]))
                    ->setArgument('$replayCache', new Definition(Psr6ReplayCache::class, [new Reference($id)]));
            }
        });
    }

    /**
     * The service `LumoAuth\LumoAuth`. `LUMOAUTH_API_KEY=` in .env is an empty text, and
     * means that no key is set. The client secret is the same. The client itself refuses an
     * empty key and an empty secret.
     *
     * @internal
     */
    public static function createClient(#[\SensitiveParameter] ?string $apiKey, ?string $baseUrl, ?string $orgId, ?string $clientId, #[\SensitiveParameter] ?string $clientSecret, ?string $customDomain, ?ClientInterface $httpClient = null): LumoAuth
    {
        return new LumoAuth(apiKey: $apiKey === '' ? null : $apiKey, baseUrl: $baseUrl, orgId: $orgId, httpClient: $httpClient, clientId: $clientId, clientSecret: $clientSecret === '' ? null : $clientSecret, customDomain: $customDomain);
    }

    /** @param array<string, mixed> $config */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $container->parameters()->set('lumoauth.default_url', LumoAuth::DEFAULT_BASE_URL);
        $services = $container->services();

        $client = $services->set(LumoAuth::class)
            ->factory([self::class, 'createClient'])
            ->arg('$apiKey', $config['api_key'])
            ->arg('$baseUrl', $config['url'])
            ->arg('$orgId', $config['org_id'])
            ->arg('$clientId', $config['client_id'])
            ->arg('$clientSecret', $config['client_secret'])
            ->arg('$customDomain', $config['custom_domain'])
            ->public();
        if ($config['http_client'] !== null) {
            $client->arg('$httpClient', service($config['http_client']));
        }
        $services->alias('lumoauth', LumoAuth::class);

        $services->set(LumoAuthAccessTokenHandler::class)
            ->arg('$lumo', service(LumoAuth::class))
            ->arg('$identifierClaim', $config['user_identifier_claim'])
            ->arg('$audience', $config['audience'])
            ->arg('$requestStack', service('request_stack')->nullOnInvalid())
            ->arg('$requiredScopes', $config['required_scopes'])
            ->arg('$requireDpop', $config['require_dpop'])
            ->arg('$publicOrigin', $config['public_origin'])
            ->arg('$resourceMetadata', $config['resource_metadata']);
        // The key store and the replay cache are added by the compiler pass when the cache pool exists.
        $container->parameters()->set('lumoauth.key_cache', $config['key_cache']);
        $services->set(LumoAuthUserProvider::class)
            ->arg('$requestStack', service('request_stack')->nullOnInvalid());
        $services->set(LumoAuthEntryPoint::class)
            ->arg('$resourceMetadata', $config['resource_metadata']);
        $services->set(LumoAuthAccessTokenExtractor::class);
        $services->set(LumoAuthAuthenticationFailureHandler::class)
            ->arg('$handler', service(LumoAuthAccessTokenHandler::class));
        if ($config['permission_voter']) {
            $services->set(LumoAuthPermissionVoter::class)
                ->arg('$lumo', service(LumoAuth::class))
                ->arg('$identifierClaim', $config['user_identifier_claim'])
                ->arg('$logger', service('logger')->nullOnInvalid())
                ->arg('$requestStack', service('request_stack')->nullOnInvalid())
                ->arg('$subjectResolver', $config['subject_resolver'] !== null ? service($config['subject_resolver']) : null)
                ->tag('security.voter');
            // A denial without a decision of LumoAuth is answered with 503 or 502, not 403.
            $services->set(LumoAuthUpstreamFailureListener::class)
                ->tag('kernel.event_listener', ['event' => 'kernel.exception', 'method' => 'onKernelException', 'priority' => LumoAuthUpstreamFailureListener::PRIORITY]);
        }

        // Personal Agent Protocol: #[RequirePoppySession] on a controller or an action.
        $services->set(RequirePoppySessionListener::class)
            ->arg('$lumo', service_closure(LumoAuth::class))
            ->arg('$publicOrigin', $config['poppy']['public_origin'])
            ->arg('$logger', service('logger')->nullOnInvalid())
            ->tag('kernel.event_listener', ['event' => 'kernel.controller', 'method' => 'onKernelController']);
        $services->set(PoppyVerificationValueResolver::class)
            ->tag('controller.argument_value_resolver', ['priority' => 120]);
    }
}
