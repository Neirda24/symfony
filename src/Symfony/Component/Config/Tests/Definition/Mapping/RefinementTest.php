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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Mapping\Refinement;
use Symfony\Component\Config\Tests\Fixtures\Mapping\AcmeConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\AttributeItemsConfig;
use Symfony\Component\Config\Tests\Fixtures\Mapping\RefinedConfig;

class RefinementTest extends TestCase
{
    #[DataProvider('provideMembers')]
    public function testMembersThatNeedThePhpDocParserAreDetectedWithoutIt(string $class, string $member, bool $expected)
    {
        $this->assertSame($expected, Refinement::hasRefinedDocType(new \ReflectionProperty($class, $member)));
    }

    public static function provideMembers(): iterable
    {
        yield 'keyword' => [RefinedConfig::class, 'workers', true];
        yield 'range with a space' => [RefinedConfig::class, 'ratio', true];
        yield 'literal' => [RefinedConfig::class, 'sameSite', true];
        yield 'shape' => [RefinedConfig::class, 'server', true];
        yield 'no PHPDoc' => [AcmeConfig::class, 'apiKey', false];
        yield 'other parameter' => [AttributeItemsConfig::class, 'clients', false];
    }
}
