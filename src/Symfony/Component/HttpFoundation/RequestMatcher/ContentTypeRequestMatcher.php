<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\RequestMatcher;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcherInterface;

/**
 * Checks the Content-Type header of a Request is the media type of one of the given formats.
 */
class ContentTypeRequestMatcher implements RequestMatcherInterface
{
    /**
     * @var string[]
     */
    private array $formats;

    /**
     * @param string[]|string $formats A format or a list of formats
     *                                 Strings can contain a comma-delimited list of formats
     */
    public function __construct(array|string $formats)
    {
        $this->formats = array_reduce((array) $formats, static fn (array $formats, string $format) => array_merge($formats, preg_split('/\s*,\s*/', $format)), []);
    }

    public function matches(Request $request): bool
    {
        if ([] === $this->formats) {
            return true;
        }

        return \in_array($request->getContentTypeFormat(), $this->formats, true);
    }
}
