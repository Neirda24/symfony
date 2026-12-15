<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Config\Tests\Definition\Mapping;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\ArrayNode;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Mapping\ConfigClass;
use Symfony\Component\Config\Definition\Mapping\Partial;
use Symfony\Component\Config\Definition\PrototypedArrayNode;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Config\Tests\Fixtures\Mapping\Plugin\AuthenticatorConfigInterface;
use Symfony\Component\Config\Tests\Fixtures\Mapping\Plugin\ChainProviderConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\Plugin\FirewallConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\Plugin\FormLoginConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\Plugin\MemoryProviderConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\Plugin\RemoteUserConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\Plugin\SecurityConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\Plugin\UserProviderConfigInterface;
use Symfony\Component\Config\Tests\Fixtures\Mapping\Plugin\X509Config;

class ConfigClassOpenTypesTest extends TestCase
{
    private const TYPES = [
        AuthenticatorConfigInterface::class => ['form_login' => FormLoginConfig::class, 'remote_user' => RemoteUserConfig::class],
        UserProviderConfigInterface::class => ['memory' => MemoryProviderConfig::class, 'chain' => ChainProviderConfig::class],
    ];

    public function testTheRegisteredClassesAddTheirKeysWithoutChangingTheMembers()
    {
        $tree = (new ConfigClass(SecurityConfig::class, self::TYPES))->createTreeBuilder('security')->buildTree();
        $members = ConfigClass::getMembers(FirewallConfig::class);

        $this->assertSame(['pattern', 'provider', 'form_login', 'remote_user'], array_keys(self::firewall($tree)->getChildren()));
        $this->assertSame(['memory', 'chain'], array_keys(self::prototype($tree, 'providers')->getChildren()));

        $types = self::TYPES;
        $types[AuthenticatorConfigInterface::class]['x509'] = X509Config::class;
        $tree = (new ConfigClass(SecurityConfig::class, $types))->createTreeBuilder('security')->buildTree();

        $this->assertSame(['pattern', 'provider', 'form_login', 'remote_user', 'x509'], array_keys(self::firewall($tree)->getChildren()));
        $this->assertSame($members, ConfigClass::getMembers(FirewallConfig::class));

        $tree = (new ConfigClass(SecurityConfig::class, self::TYPES))->createTreeBuilder('security')->buildTree();

        $this->assertSame(['pattern', 'provider', 'form_login', 'remote_user'], array_keys(self::firewall($tree)->getChildren()));
    }

    public function testTheConfiguredSectionsAndTheSelectedProviderAreHydrated()
    {
        $config = $this->process([
            [
                'providers' => ['users' => ['memory' => ['users' => ['admin' => ['ROLE_ADMIN']]]], 'all' => ['chain' => ['providers' => ['users']]]],
                'firewalls' => ['main' => ['pattern' => '^/', 'remote_user' => ['provider' => 'users'], 'form_login' => null]],
            ],
            ['firewalls' => ['main' => ['form_login' => false]], 'providers' => ['users' => ['memory' => ['users' => ['admin' => ['ROLE_USER']]]]]],
        ]);

        $this->assertEquals(new SecurityConfig(
            ['users' => new MemoryProviderConfig(['admin' => ['ROLE_ADMIN', 'ROLE_USER']]), 'all' => new ChainProviderConfig(['users'])],
            ['main' => new FirewallConfig('^/', authenticators: ['remote_user' => new RemoteUserConfig('users')])],
        ), $config);

        $config = $this->process([['firewalls' => ['main' => ['pattern' => '^/', 'remote_user' => [], 'form_login' => ['check_path' => '/in']]]]]);

        $this->assertEquals(['form_login' => new FormLoginConfig('/in'), 'remote_user' => new RemoteUserConfig()], $config->firewalls['main']->authenticators);
    }

    public function testACallbackDefinesASectionThatStaysAnArray()
    {
        $types = self::TYPES;
        $types[AuthenticatorConfigInterface::class]['http_basic'] = static function (ArrayNodeDefinition $node): void {
            $node->children()->scalarNode('realm')->defaultValue('Secured Area')->end();
        };
        $types[UserProviderConfigInterface::class]['ldap'] = static function (ArrayNodeDefinition $node): void {
            $node->children()->scalarNode('service')->isRequired()->end();
        };
        $configClass = new ConfigClass(SecurityConfig::class, $types);
        $processed = (new Processor())->process($configClass->createTreeBuilder('security')->buildTree(), [[
            'providers' => ['users' => ['ldap' => ['service' => 'ldap.client']]],
            'firewalls' => ['main' => ['pattern' => '^/', 'http_basic' => null, 'form_login' => null]],
        ]]);

        $config = $configClass->hydrate($processed, 'security');

        $this->assertEquals(['users' => ['ldap' => ['service' => 'ldap.client']]], $config->providers);
        $this->assertEquals(['form_login' => new FormLoginConfig(), 'http_basic' => ['realm' => 'Secured Area']], $config->firewalls['main']->authenticators);
        $this->assertSame(['pattern' => '^/', 'form_login' => [], 'http_basic' => ['realm' => 'Secured Area']], (new ConfigClass(FirewallConfig::class, $types))->toArray($config->firewalls['main']));
    }

    public function testAKeyNoClassIsRegisteredForIsRejected()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Unrecognized option "x509" under "security.firewalls.main"');

        $this->process([['firewalls' => ['main' => ['pattern' => '^/', 'x509' => []]]]]);
    }

    public function testMapCreatesTheConfiguredSections()
    {
        $configClass = new ConfigClass(SecurityConfig::class, self::TYPES);
        $processed = (new Processor())->process($configClass->createTreeBuilder('security')->buildTree(), [[
            'providers' => ['users' => ['memory' => []]],
            'firewalls' => ['main' => ['pattern' => '^/', 'form_login' => ['check_path' => '/in']]],
        ]]);

        $config = $configClass->map($processed, self::create(...), 'security');

        $this->assertEquals(self::create(SecurityConfig::class, [
            'providers' => ['users' => self::create(MemoryProviderConfig::class, ['users' => []])],
            'firewalls' => ['main' => self::create(FirewallConfig::class, [
                'pattern' => '^/',
                'provider' => null,
                'authenticators' => ['form_login' => self::create(FormLoginConfig::class, ['checkPath' => '/in', 'usernameParameter' => '_username'])],
            ])],
        ]), $config);
    }

    public function testToArraySetsTheSectionsNextToTheOtherMembers()
    {
        $configClass = new ConfigClass(FirewallConfig::class, self::TYPES);

        $this->assertSame(
            ['pattern' => '^/', 'form_login' => ['check_path' => '/in'], 'remote_user' => []],
            $configClass->toArray(new FirewallConfig('^/', authenticators: ['form_login' => new FormLoginConfig('/in'), 'remote_user' => new RemoteUserConfig()])),
        );
        $this->assertSame(
            ['pattern' => '^/', 'form_login' => ['check_path' => '/in']],
            $configClass->toArray(FirewallConfig::with(pattern: '^/', formLogin: Partial::of(FormLoginConfig::class, checkPath: '/in'))),
        );

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The "x509" key of the member "$authenticators" does not accept "Symfony\Component\Config\Tests\Fixtures\Mapping\Plugin\X509Config", the registered keys are "form_login", "remote_user".');

        $configClass->toArray(FirewallConfig::with(pattern: '^/', x509: new X509Config()));
    }

    private function process(array $configs): SecurityConfig
    {
        $configClass = new ConfigClass(SecurityConfig::class, self::TYPES);

        return $configClass->hydrate((new Processor())->process($configClass->createTreeBuilder('security')->buildTree(), $configs), 'security');
    }

    private static function create(string $class, array $values): object
    {
        return (object) ['class' => $class, 'values' => $values];
    }

    private static function prototype(ArrayNode $tree, string $key): ArrayNode
    {
        $node = $tree->getChildren()[$key];
        \assert($node instanceof PrototypedArrayNode);

        return $node->getPrototype();
    }

    private static function firewall(ArrayNode $tree): ArrayNode
    {
        return self::prototype($tree, 'firewalls');
    }
}
