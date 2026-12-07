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
 * Checks the presence of HTTP query parameters of a Request, and that their values match regular expressions.
 *
 * @author Alexandre Daubois <alex.daubois@gmail.com>
 */
class QueryParameterRequestMatcher implements RequestMatcherInterface
{
    /**
     * @var string[]
     */
    private array $parameters;

    /**
     * @var array<string, string>
     */
    private array $regexps = [];

    /**
     * @param array<int|string, string>|string $parameters A parameter or a list of parameters, a string key mapping a parameter to a regular expression its value must match
     *                                                     Strings can contain a comma-delimited list of query parameters
     */
    public function __construct(array|string $parameters)
    {
        $names = [];
        foreach ((array) $parameters as $parameter => $value) {
            if (\is_string($parameter)) {
                $this->regexps[$parameter] = $value;
                continue;
            }

            $names[] = $value;
        }

        $this->parameters = array_reduce($names, static fn (array $parameters, string $parameter) => array_merge($parameters, preg_split('/\s*,\s*/', $parameter)), []);
    }

    public function matches(Request $request): bool
    {
        if ([] !== array_diff($this->parameters, $request->query->keys())) {
            return false;
        }

        foreach ($this->regexps as $parameter => $regexp) {
            $value = $request->query->all()[$parameter] ?? null;

            if (false === \is_string($value)) {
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
