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
use Symfony\Component\HttpFoundation\RequestMatcher\ContentTypeRequestMatcher;

class ContentTypeRequestMatcherTest extends TestCase
{
    #[DataProvider('getData')]
    public function test(array|string $formats, ?string $contentType, bool $matches)
    {
        $request = Request::create('https://example.com', 'POST');
        if (null !== $contentType) {
            $request->headers->set('Content-Type', $contentType);
        }

        $this->assertSame($matches, (new ContentTypeRequestMatcher($formats))->matches($request));
    }

    public static function getData(): \Generator
    {
        yield 'Matching format' => ['json', 'application/json', true];
        yield 'Media type parameters' => ['json', 'application/json; charset=utf-8', true];
        yield 'Structured syntax suffix' => ['json', 'application/merge-patch+json', true];
        yield 'Comma-delimited list' => ['form, json', 'application/json', true];
        yield 'List' => [['form', 'json'], 'multipart/form-data; boundary=x', true];
        yield 'No format' => [[], 'application/json', true];
        yield 'Other format' => ['json', 'application/xml', false];
        yield 'No Content-Type header' => ['json', null, false];
    }
}
