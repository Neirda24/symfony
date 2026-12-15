<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Routing\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Exception\InvalidArgumentException;
use Symfony\Component\Routing\Exception\LogicException;
use Symfony\Component\Routing\Matcher\CompiledUrlMatcher;
use Symfony\Component\Routing\Matcher\Dumper\CompiledUrlMatcherDumper;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\RouteVariants;

class RouteVariantsTest extends TestCase
{
    public function testGroupsVariantsOnTheFirstRoute()
    {
        $routes = new RouteCollection();
        $routes->add('product_json', new Route('/products/{id}', ['_controller' => 'json'], options: ['variant' => ['formats' => 'json']]));
        $routes->add('product_html', new Route('/products/{id}', ['_controller' => 'html'], options: ['variant' => ['formats' => ['html'], 'is_granted' => 'ROLE_ADMIN']]));
        $routes->add('product_other', new Route('/products/{id}', ['_controller' => 'other']));

        RouteVariants::group($routes);

        $this->assertSame([
            'anchor' => 'product_json',
            'variables' => ['id'],
            'routes' => [
                'product_json' => ['criteria' => ['formats' => ['json']], 'defaults' => ['_controller' => 'json']],
                'product_html' => ['criteria' => ['formats' => ['html'], 'is_granted' => ['ROLE_ADMIN']], 'defaults' => ['_controller' => 'html']],
                'product_other' => ['criteria' => [], 'defaults' => ['_controller' => 'other']],
            ],
        ], $routes->get('product_json')->getDefault(RouteVariants::DEFAULT));
        $this->assertFalse($routes->get('product_html')->hasDefault(RouteVariants::DEFAULT));
        $this->assertFalse($routes->get('product_other')->hasDefault(RouteVariants::DEFAULT));
    }

    public function testGroupIsIdempotent()
    {
        $routes = new RouteCollection();
        $routes->add('a', new Route('/a', ['_controller' => 'a']));
        $routes->add('b', new Route('/a', ['_controller' => 'b'], options: ['variant' => ['headers' => ['X-Version' => '^2$']]]));

        $expected = RouteVariants::group($routes)->get('a')->getDefault(RouteVariants::DEFAULT);

        $this->assertSame($expected, RouteVariants::group($routes)->get('a')->getDefault(RouteVariants::DEFAULT));
    }

    public function testSingleRouteWithVariantOption()
    {
        $routes = new RouteCollection();
        $routes->add('a', new Route('/a', options: ['variant' => ['formats' => 'json']]));

        RouteVariants::group($routes);

        $this->assertSame(['a'], array_keys($routes->get('a')->getDefault(RouteVariants::DEFAULT)['routes']));
    }

    public function testRoutesWithoutVariantOptionAreLeftAlone()
    {
        $routes = new RouteCollection();
        $routes->add('a', new Route('/a'));
        $routes->add('b', new Route('/a'));

        RouteVariants::group($routes);

        $this->assertFalse($routes->get('a')->hasDefault(RouteVariants::DEFAULT));
    }

    public function testRoutesThatMatchOtherRequestsAreNotVariants()
    {
        $routes = new RouteCollection();
        $routes->add('get', new Route('/a', methods: ['GET'], options: ['variant' => ['formats' => 'json']]));
        $routes->add('put', new Route('/a', methods: ['PUT'], options: ['variant' => ['formats' => 'json']]));
        $routes->add('host', new Route('/a', host: 'api.example.com', options: ['variant' => ['formats' => 'json']]));
        $routes->add('condition', new Route('/a', options: ['variant' => ['formats' => 'json']], condition: 'context.getMethod() == "GET"'));

        RouteVariants::group($routes);

        foreach ($routes as $name => $route) {
            $this->assertSame([$name], array_keys($route->getDefault(RouteVariants::DEFAULT)['routes']));
        }
    }

    public function testVariantsMustShareTheirFirewall()
    {
        $routes = new RouteCollection();
        $routes->add('a', new Route('/a', ['_firewall' => 'main']));
        $routes->add('b', new Route('/a', ['_firewall' => 'api'], options: ['variant' => ['formats' => 'json']]));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Routes "a" and "b" are variants of the same resource, so they must have the same "_firewall" default.');

        RouteVariants::group($routes);
    }

    public function testUnknownCriterion()
    {
        $routes = new RouteCollection();
        $routes->add('a', new Route('/a', options: ['variant' => ['format' => 'json']]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The "variant" option of route "a" has unknown criteria "format", expected any of "formats", "content_formats", "headers", "is_granted".');

        RouteVariants::group($routes);
    }

    public function testInvalidOption()
    {
        $routes = new RouteCollection();
        $routes->add('a', new Route('/a', options: ['variant' => 'json']));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The "variant" option of route "a" must be an array, "string" given.');

        RouteVariants::group($routes);
    }

    public function testCompiledMatcherReturnsTheVariants()
    {
        $routes = new RouteCollection();
        $routes->add('product_json', new Route('/products/{id}', ['_controller' => 'json'], options: ['variant' => ['formats' => 'json']]));
        $routes->add('product_html', new Route('/products/{id}', ['_controller' => 'html'], options: ['variant' => ['formats' => 'html']]));

        $compiledRoutes = (new CompiledUrlMatcherDumper(RouteVariants::group($routes)))->getCompiledRoutes();
        $parameters = (new CompiledUrlMatcher($compiledRoutes, new RequestContext()))->match('/products/42');

        $this->assertSame('product_json', $parameters['_route']);
        $this->assertSame('42', $parameters['id']);
        $this->assertSame(['product_json', 'product_html'], array_keys($parameters[RouteVariants::DEFAULT]['routes']));
    }
}
