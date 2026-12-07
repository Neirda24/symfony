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
use Symfony\Component\HttpFoundation\RequestMatcher\AcceptRequestMatcher;

class AcceptRequestMatcherTest extends TestCase
{
    #[DataProvider('getData')]
    public function test(array|string $formats, ?string $accept, bool $matches)
    {
        $request = Request::create('https://example.com');
        $request->headers->remove('Accept');
        if (null !== $accept) {
            $request->headers->set('Accept', $accept);
        }

        $this->assertSame($matches, (new AcceptRequestMatcher($formats))->matches($request));
    }

    public static function getData(): \Generator
    {
        yield 'Accepted format' => ['json', 'application/json', true];
        yield 'Comma-delimited list' => ['html, json', 'application/json', true];
        yield 'List' => [['html', 'json'], 'application/json', true];
        yield 'Wildcard' => ['json', 'text/html,*/*;q=0.8', true];
        yield 'No Accept header' => ['json', null, true];
        yield 'No format' => [[], 'application/json', true];
        yield 'Not accepted' => ['json', 'text/html', false];
        yield 'Excluded with q=0' => ['json', 'application/json;q=0,*/*', false];
    }
}
