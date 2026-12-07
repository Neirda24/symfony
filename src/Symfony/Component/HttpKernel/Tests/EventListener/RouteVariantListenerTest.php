<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpKernel\Tests\EventListener;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\EventListener\RouterListener;
use Symfony\Component\HttpKernel\EventListener\RouteVariantListener;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotAcceptableHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\RouteVariants;

class RouteVariantListenerTest extends TestCase
{
    public function testFormats()
    {
        $routes = $this->createRoutes([
            'product_json' => ['_controller' => 'json', '_format' => 'json', 'variant' => ['formats' => 'json']],
            'product_html' => ['_controller' => 'html', 'variant' => ['formats' => 'html']],
        ]);

        $request = $this->handle($routes, '/products/42', ['HTTP_ACCEPT' => 'text/html,application/xhtml+xml,*/*;q=0.8']);

        $this->assertSame('product_html', $request->attributes->get('_route'));
        $this->assertSame('html', $request->attributes->get('_controller'));
        $this->assertSame('42', $request->attributes->get('id'));
        $this->assertFalse($request->attributes->has('_format'));
        $this->assertFalse($request->attributes->has('_route_variants'));
        $this->assertSame(['id' => '42'], $request->attributes->get('_route_params'));

        $request = $this->handle($routes, '/products/42', ['HTTP_ACCEPT' => 'application/json']);

        $this->assertSame('product_json', $request->attributes->get('_route'));
        $this->assertSame(['_format' => 'json', 'id' => '42'], $request->attributes->get('_route_params'));
    }

    public function testRequestFormat()
    {
        $routes = $this->createRoutes([
            'product_html' => ['_controller' => 'html', '_format' => 'json', 'variant' => ['formats' => 'html']],
            'product_data' => ['_controller' => 'data', 'variant' => ['formats' => ['json', 'xml']]],
        ]);

        $this->assertSame('xml', $this->handle($routes, '/products/42', ['HTTP_ACCEPT' => 'application/xml'])->getRequestFormat());
        $this->assertSame('json', $this->handle($routes, '/products/42', ['HTTP_ACCEPT' => 'text/html'])->getRequestFormat());
    }

    public function testNoAcceptableFormat()
    {
        $routes = $this->createRoutes([
            'product_json' => ['_controller' => 'json', 'variant' => ['formats' => 'json']],
            'product_html' => ['_controller' => 'html', 'variant' => ['formats' => 'html']],
        ]);

        $this->expectException(NotAcceptableHttpException::class);

        $this->handle($routes, '/products/42', ['HTTP_ACCEPT' => 'application/xml']);
    }

    public function testVariantWithoutFormatsServesTheOtherFormats()
    {
        $routes = $this->createRoutes([
            'product' => ['_controller' => 'any'],
            'product_json' => ['_controller' => 'json', 'variant' => ['formats' => 'json']],
        ]);

        $this->assertSame('any', $this->handle($routes, '/products/42', ['HTTP_ACCEPT' => 'application/xml'])->attributes->get('_controller'));
        $this->assertSame('json', $this->handle($routes, '/products/42', ['HTTP_ACCEPT' => 'application/json'])->attributes->get('_controller'));
    }

    public function testContentFormats()
    {
        $routes = $this->createRoutes([
            'product_json' => ['_controller' => 'json', 'variant' => ['content_formats' => 'json']],
            'product_form' => ['_controller' => 'form', 'variant' => ['content_formats' => 'form']],
        ], ['PUT']);

        $this->assertSame('form', $this->handle($routes, '/products/42', ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], 'PUT')->attributes->get('_controller'));

        $this->expectException(UnsupportedMediaTypeHttpException::class);

        $this->handle($routes, '/products/42', ['CONTENT_TYPE' => 'application/xml'], 'PUT');
    }

    public function testHeaders()
    {
        $routes = $this->createRoutes([
            'product_v2' => ['_controller' => 'v2', 'variant' => ['headers' => ['X-Api-Version' => '^2$']]],
            'product_v3' => ['_controller' => 'v3', 'variant' => ['headers' => ['X-Api-Version' => '^3$']]],
        ]);

        $this->assertSame('v3', $this->handle($routes, '/products/42', ['HTTP_X_API_VERSION' => '3'])->attributes->get('_controller'));

        $this->expectException(NotFoundHttpException::class);

        $this->handle($routes, '/products/42', ['HTTP_X_API_VERSION' => '4']);
    }

    public function testIsGranted()
    {
        $routes = $this->createRoutes([
            'product' => ['_controller' => 'public'],
            'product_admin' => ['_controller' => 'admin', 'variant' => ['is_granted' => 'ROLE_ADMIN']],
        ]);

        $this->assertSame('admin', $this->handle($routes, '/products/42', isGranted: static fn (string $attribute) => 'ROLE_ADMIN' === $attribute)->attributes->get('_controller'));
        $this->assertSame('public', $this->handle($routes, '/products/42', isGranted: static fn () => false)->attributes->get('_controller'));
    }

    public function testNoGrantedVariant()
    {
        $routes = $this->createRoutes([
            'product_admin' => ['_controller' => 'admin', 'variant' => ['is_granted' => 'ROLE_ADMIN']],
        ]);

        $this->expectException(AccessDeniedHttpException::class);

        $this->handle($routes, '/products/42', isGranted: static fn () => false);
    }

    public function testIsGrantedRequiresTheSecurityBundle()
    {
        $routes = $this->createRoutes([
            'product_admin' => ['_controller' => 'admin', 'variant' => ['is_granted' => 'ROLE_ADMIN']],
        ]);

        $this->expectException(\LogicException::class);

        $this->handle($routes, '/products/42');
    }

    public function testResponseVariesOnWhatTheChoiceDependsOn()
    {
        $routes = $this->createRoutes([
            'product' => ['_controller' => 'public', 'variant' => ['formats' => ['json', 'html']]],
            'product_v2' => ['_controller' => 'v2', 'variant' => ['headers' => ['X-Api-Version' => '^2$', 'X-Tenant, X-Region']]],
            'product_admin' => ['_controller' => 'admin', 'variant' => ['is_granted' => 'ROLE_ADMIN']],
        ]);
        $listener = new RouteVariantListener(static fn () => false);

        $request = $this->handle($routes, '/products/42', ['HTTP_ACCEPT' => 'application/json'], listener: $listener);
        $response = new Response();
        $response->setVary('Accept-Encoding');
        $response->setPublic();
        $listener->onKernelResponse(new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $response));

        $this->assertSame('public', $request->attributes->get('_controller'));
        $this->assertSame(['Accept-Encoding', 'Accept', 'X-Api-Version', 'X-Tenant', 'X-Region'], $response->getVary());
        $this->assertTrue($response->headers->hasCacheControlDirective('private'));
        $this->assertFalse($response->headers->hasCacheControlDirective('public'));
    }

    public function testResponseOfAnotherRouteDoesNotVary()
    {
        $routes = new RouteCollection();
        $routes->add('product', new Route('/products/{id}', ['_controller' => 'any']));
        $listener = new RouteVariantListener();

        $request = $this->handle($routes, '/products/42', listener: $listener);
        $response = new Response();
        $response->setPublic();
        $listener->onKernelResponse(new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $response));

        $this->assertSame([], $response->getVary());
        $this->assertTrue($response->headers->hasCacheControlDirective('public'));
    }

    public function testRoutesWithoutVariantsAreLeftAlone()
    {
        $routes = new RouteCollection();
        $routes->add('product', new Route('/products/{id}', ['_controller' => 'any']));

        $request = $this->handle($routes, '/products/42');

        $this->assertSame('product', $request->attributes->get('_route'));
        $this->assertSame('any', $request->attributes->get('_controller'));
    }

    /**
     * @param array<string, array> $variants
     */
    private function createRoutes(array $variants, array $methods = []): RouteCollection
    {
        $routes = new RouteCollection();
        foreach ($variants as $name => $defaults) {
            $options = isset($defaults['variant']) ? ['variant' => $defaults['variant']] : [];
            unset($defaults['variant']);
            $routes->add($name, new Route('/products/{id}', $defaults, options: $options, methods: $methods));
        }

        return $routes;
    }

    private function handle(RouteCollection $routes, string $uri, array $server = [], string $method = 'GET', ?\Closure $isGranted = null, ?RouteVariantListener $listener = null): Request
    {
        $request = Request::create($uri, $method, server: $server);
        $requestStack = new RequestStack();
        $requestStack->push($request);
        $kernel = $this->createStub(HttpKernelInterface::class);

        (new RouterListener(new UrlMatcher(RouteVariants::group($routes), new RequestContext()), $requestStack))->onKernelRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        ($listener ?? new RouteVariantListener($isGranted))->onKernelRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));

        return $request;
    }
}
