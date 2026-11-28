<?php

declare(strict_types=1);

namespace LumoAuth\Symfony;

use LumoAuth\LumoAuth;
use LumoAuth\Symfony\Poppy\PoppyVerificationValueResolver;
use LumoAuth\Symfony\Poppy\RequirePoppySessionListener;
use LumoAuth\Symfony\Security\LumoAuthAccessTokenHandler;
use LumoAuth\Symfony\Security\LumoAuthEntryPoint;
use LumoAuth\Symfony\Security\LumoAuthPermissionVoter;
use LumoAuth\Symfony\Security\LumoAuthUserProvider;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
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
 * Then autowire `LumoAuth\LumoAuth` anywhere, and optionally authenticate
 * API requests with LumoAuth bearer tokens:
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
                ->scalarNode('http_client')->defaultNull()->info('Service id of a PSR-18 client; discovered when null')->end()
                ->scalarNode('user_identifier_claim')->defaultValue('sub')->info('userinfo claim used as the Symfony user identifier')->end()
                ->scalarNode('audience')->defaultValue('%env(default::LUMOAUTH_AUDIENCE)%')->info('The identifier of your API, such as https://api.example.com. When set, the access-token handler accepts only JWT access tokens whose aud names it')->end()
                ->booleanNode('permission_voter')->defaultTrue()->info('Register the voter that asks LumoAuth about permission attributes such as documents.edit')->end()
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

    /** @param array<string, mixed> $config */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $container->parameters()->set('lumoauth.default_url', LumoAuth::DEFAULT_BASE_URL);
        $services = $container->services();

        $client = $services->set(LumoAuth::class)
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
            ->arg('$audience', $config['audience']);
        $services->set(LumoAuthUserProvider::class);
        $services->set(LumoAuthEntryPoint::class);
        if ($config['permission_voter']) {
            $services->set(LumoAuthPermissionVoter::class)
                ->arg('$lumo', service(LumoAuth::class))
                ->arg('$identifierClaim', $config['user_identifier_claim'])
                ->arg('$logger', service('logger')->nullOnInvalid())
                ->tag('security.voter');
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
