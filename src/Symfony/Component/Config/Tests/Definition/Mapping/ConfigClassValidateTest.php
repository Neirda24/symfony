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
use Symfony\Component\Config\Definition\Attribute\Validate;
use Symfony\Component\Config\Definition\BaseNode;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Mapping\ConfigClass;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Config\Tests\Fixtures\Mapping\BoundsConfig;

class ConfigClassValidateTest extends TestCase
{
    protected function tearDown(): void
    {
        BaseNode::resetPlaceholders();
    }

    public function testValidationMethodsCheckTheProcessedConfiguration()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Invalid configuration for path "acme": The minimum 5 exceeds the maximum 1.');

        $this->hydrate([['min' => 5, 'max' => 1]]);
    }

    public function testValidationMethodsCheckTheItemsOfCollections()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Invalid configuration for path "acme.endpoints.0": The URL "http://example.com" does not use HTTPS.');

        $this->hydrate([['endpoints' => [['url' => 'http://example.com']]]]);
    }

    public function testAValidationMethodRunsWhenAnotherMemberComesFromAnEnvVar()
    {
        BaseNode::setPlaceholderUniquePrefix('env_123');

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Invalid configuration for path "acme": The minimum 5 exceeds the maximum 1.');

        $this->hydrate([['min' => 5, 'max' => 1, 'timeout' => 'env_123_TIMEOUT']]);
    }

    public function testAValidationMethodWaitsForTheValuesOfTheEnvVarsItReads()
    {
        BaseNode::setPlaceholderUniquePrefix('env_123');

        // the placeholder of a string member does not start with "https://", but it is no URL to check
        $config = $this->hydrate([['min' => 5, 'max' => 'env_123_MAX', 'endpoint' => ['url' => 'env_123_URL']]]);

        $this->assertSame(5, $config->min);
        $this->assertSame('env_123_URL', $config->endpoint->url);
    }

    public function testMapPassesTheValidationMethodsThatWaitForEnvVars()
    {
        BaseNode::setPlaceholderUniquePrefix('env_123');
        $configClass = new ConfigClass(BoundsConfig::class);
        $config = (new Processor())->process($configClass->createTreeBuilder('acme')->buildTree(), [['min' => 5, 'max' => 'env_123_MAX']]);

        $checks = $configClass->map($config, static fn (string $class, array $values, bool $arguments, ?array $factory, array $checks = []): object => (object) ($checks ?: $values), 'acme');

        $this->assertEquals((object) [['checkBounds', ['min' => 5, 'max' => (object) ['env_123_MAX', 'acme.max']]]], $checks);
    }

    public function testAValidationMethodMustBePublicAndStatic()
    {
        $class = new class {
            public function __construct(
                public readonly int $max = 1,
            ) {
            }

            #[Validate]
            public function check(int $max): void
            {
            }
        };

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('::check()" must be public and static: it receives the members it checks, and the container calls it once the env vars that give them are resolved.');

        (new ConfigClass($class::class))->createTreeBuilder('acme');
    }

    public function testTheParametersOfAValidationMethodNameMembers()
    {
        $class = new class {
            public function __construct(
                public readonly int $max = 1,
            ) {
            }

            #[Validate]
            public static function check(int $maximum): void
            {
            }
        };

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The parameter "$maximum" of the validation method "'.$class::class.'::check()" must be named after a member of the class: "$max".');

        (new ConfigClass($class::class))->createTreeBuilder('acme');
    }

    private function hydrate(array $configs): BoundsConfig
    {
        $configClass = new ConfigClass(BoundsConfig::class);

        return $configClass->hydrate((new Processor())->process($configClass->createTreeBuilder('acme')->buildTree(), $configs), 'acme');
    }
}
