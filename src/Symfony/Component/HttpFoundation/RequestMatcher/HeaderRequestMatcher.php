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
 * Checks the presence of HTTP headers in a Request, and that their values match regular expressions.
 *
 * @author Alexandre Daubois <alex.daubois@gmail.com>
 */
class HeaderRequestMatcher implements RequestMatcherInterface
{
    /**
     * @var string[]
     */
    private array $headers;

    /**
     * @var array<string, string>
     */
    private array $regexps = [];

    /**
     * @param array<int|string, string>|string $headers A header or a list of headers, a string key mapping a header to a regular expression its value must match
     *                                                  Strings can contain a comma-delimited list of headers
     */
    public function __construct(array|string $headers)
    {
        $names = [];
        foreach ((array) $headers as $header => $value) {
            if (\is_string($header)) {
                $this->regexps[$header] = $value;
                continue;
            }

            $names[] = $value;
        }

        $this->headers = array_reduce($names, static fn (array $headers, string $header) => array_merge($headers, preg_split('/\s*,\s*/', $header)), []);
    }

    public function matches(Request $request): bool
    {
        foreach ($this->headers as $header) {
            if (false === $request->headers->has($header)) {
                return false;
            }
        }

        foreach ($this->regexps as $header => $regexp) {
            if (null === $value = $request->headers->get($header)) {
                return false;
            }
            // "s" and "D" make "." and "$" read newlines the same way as the router
            if (1 !== preg_match('{'.$regexp.'}sD', $value)) {
                return false;
            }
        }

        return true;
    }
}
