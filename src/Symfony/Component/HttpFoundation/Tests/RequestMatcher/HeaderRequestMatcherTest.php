<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\Tests\RequestMatcher;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcher\HeaderRequestMatcher;

class HeaderRequestMatcherTest extends TestCase
{
    #[DataProvider('getDataForArray')]
    public function testArray(array $headers, bool $matches)
    {
        $matcher = new HeaderRequestMatcher(['x-foo', 'bar']);

        $request = Request::create('https://example.com');
        foreach ($headers as $k => $v) {
            $request->headers->set($k, $v);
        }

        $this->assertSame($matches, $matcher->matches($request));
    }

    #[DataProvider('getDataForArray')]
    public function testCommaSeparatedString(array $headers, bool $matches)
    {
        $matcher = new HeaderRequestMatcher('x-foo, bar');

        $request = Request::create('https://example.com');
        foreach ($headers as $k => $v) {
            $request->headers->set($k, $v);
        }

        $this->assertSame($matches, $matcher->matches($request));
    }

    #[DataProvider('getDataForSingleString')]
    public function testSingleString(array $headers, bool $matches)
    {
        $matcher = new HeaderRequestMatcher('x-foo');

        $request = Request::create('https://example.com');
        foreach ($headers as $k => $v) {
            $request->headers->set($k, $v);
        }

        $this->assertSame($matches, $matcher->matches($request));
    }

    #[DataProvider('getDataForRegexps')]
    public function testRegexps(array|string $matcherHeaders, array $headers, bool $matches)
    {
        $matcher = new HeaderRequestMatcher($matcherHeaders);

        $request = Request::create('https://example.com');
        foreach ($headers as $k => $v) {
            $request->headers->set($k, $v);
        }

        $this->assertSame($matches, $matcher->matches($request));
    }

    public static function getDataForRegexps(): \Generator
    {
        yield 'Matching value' => [['X-Api-Version' => '^2(\.\d+)?$'], ['X-Api-Version' => '2.1'], true];
        yield 'Case insensitive name' => [['x-api-version' => '^2$'], ['X-API-VERSION' => '2'], true];
        yield 'Unanchored regex' => [['X-Api-Version' => '2'], ['X-Api-Version' => '12'], true];
        yield 'Value not matching' => [['X-Api-Version' => '^2$'], ['X-Api-Version' => '3'], false];
        yield 'Missing header' => [['X-Api-Version' => '^2$'], [], false];
        yield 'Trailing newline' => [['X-Api-Version' => '^2$'], ['X-Api-Version' => "2\n"], false];
        yield 'Mixed with names' => [['x-foo', 'X-Api-Version' => '^2$'], ['X-Foo' => 'foo', 'X-Api-Version' => '2'], true];
        yield 'Mixed with a missing name' => [['x-foo', 'X-Api-Version' => '^2$'], ['X-Api-Version' => '2'], false];
    }

    public static function getDataForArray(): \Generator
    {
        yield 'Superfluous header' => [['X-Foo' => 'foo', 'bar' => 'bar', 'baz' => 'baz'], true];
        yield 'Exact match' => [['X-Foo' => 'foo', 'bar' => 'bar'], true];
        yield 'Case insensitivity' => [['x-foo' => 'foo', 'BAR' => 'bar'], true];
        yield 'Only one header matching' => [['bar' => 'bar', 'baz' => 'baz'], false];
        yield 'Only one header' => [['X-foo' => 'foo'], false];
        yield 'Header name as a value' => [['X-foo'], false];
        yield 'Empty headers' => [[], false];
    }

    public static function getDataForSingleString(): \Generator
    {
        yield 'Superfluous header' => [['X-Foo' => 'foo', 'bar' => 'bar'], true];
        yield 'Exact match' => [['X-foo' => 'foo'], true];
        yield 'Case insensitivity' => [['x-foo' => 'foo'], true];
        yield 'Header name as a value' => [['X-foo'], false];
        yield 'Empty headers' => [[], false];
    }
}
