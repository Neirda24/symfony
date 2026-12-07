<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpKernel\EventListener;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcher\ContentTypeRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcher\HeaderRequestMatcher;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotAcceptableHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Switches the matched route to the variant of its resource that suits the request best, and tells caches what the choice depends on.
 */
class RouteVariantListener implements EventSubscriberInterface
{
    /**
     * @var \WeakMap<Request, array{headers: string[], private: bool}>
     */
    private \WeakMap $varies;

    /**
     * @param (\Closure(string): bool)|null $isGranted Checks an "is_granted" criterion against the current user
     */
    public function __construct(
        private ?\Closure $isGranted = null,
    ) {
        $this->varies = new \WeakMap();
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();

        if (null === $variants = $request->attributes->get('_route_variants')) {
            return;
        }

        $request->attributes->remove('_route_variants');
        // set before selecting, so that the error responses vary too
        $this->varies[$request] = $this->getVary($variants['routes']);
        $this->switchRoute($request, $variants, $this->select($request, $variants['routes']));
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        if (null === $vary = $this->varies[$event->getRequest()] ?? null) {
            return;
        }

        if ([] !== $vary['headers']) {
            $event->getResponse()->setVary($vary['headers'], false);
        }
        if (true === $vary['private']) {
            $event->getResponse()->setPrivate();
        }
    }

    /**
     * Returns the name of the variant that suits the request best.
     *
     * @param array<string, array{criteria: array<string, array>, defaults: array}> $routes
     *
     * @throws UnsupportedMediaTypeHttpException|NotFoundHttpException|AccessDeniedHttpException|NotAcceptableHttpException When none does
     */
    public function select(Request $request, array $routes): string
    {
        $routes = array_filter($routes, static fn (array $route) => (new ContentTypeRequestMatcher($route['criteria']['content_formats'] ?? []))->matches($request));

        if ([] === $routes) {
            throw new UnsupportedMediaTypeHttpException(\sprintf('No variant of the route accepts the "%s" media type.', $request->headers->get('Content-Type', '')));
        }

        $routes = array_filter($routes, static fn (array $route) => (new HeaderRequestMatcher($route['criteria']['headers'] ?? []))->matches($request));

        if ([] === $routes) {
            throw new NotFoundHttpException('No variant of the route matches the headers of the request.');
        }

        $routes = array_filter($routes, $this->isRouteGranted(...));

        if ([] === $routes) {
            throw new AccessDeniedHttpException('No variant of the route is granted to the current user.');
        }

        $formats = array_unique(array_merge(...array_values(array_map(static fn (array $route) => $route['criteria']['formats'] ?? [], $routes))));

        if ([] !== $formats) {
            $format = $request->negotiateFormat($formats);
            // without an acceptable format, only the variants that declare none can serve the request
            $routes = array_filter($routes, static fn (array $route) => false === isset($route['criteria']['formats']) || true === \in_array($format, $route['criteria']['formats'], true));
        }

        if ([] === $routes) {
            throw new NotAcceptableHttpException(\sprintf('No variant of the route can be sent in a format the "%s" Accept header allows, available formats are "%s".', $request->headers->get('Accept', ''), implode('", "', $formats)));
        }

        // the variant that declares the most criteria wins, declaration order breaks ties
        uasort($routes, static fn (array $a, array $b) => \count($b['criteria']) <=> \count($a['criteria']));

        return array_key_first($routes);
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // after the firewall, so that "is_granted" criteria know the user
            KernelEvents::REQUEST => [['onKernelRequest', 4]],
            KernelEvents::RESPONSE => 'onKernelResponse',
        ];
    }

    /**
     * @return array{headers: string[], private: bool}
     */
    private function getVary(array $routes): array
    {
        $headers = [];
        $private = false;

        foreach ($routes as $route) {
            if (isset($route['criteria']['formats'])) {
                $headers[] = 'Accept';
            }
            if (isset($route['criteria']['content_formats'])) {
                $headers[] = 'Content-Type';
            }
            foreach ($route['criteria']['headers'] ?? [] as $key => $value) {
                array_push($headers, ...(\is_string($key) ? [$key] : preg_split('/\s*,\s*/', $value)));
            }
            if (isset($route['criteria']['is_granted'])) {
                $private = true;
            }
        }

        return ['headers' => array_values(array_unique($headers)), 'private' => $private];
    }

    private function isRouteGranted(array $route): bool
    {
        if (false === isset($route['criteria']['is_granted'])) {
            return true;
        }

        if (null === $this->isGranted) {
            throw new \LogicException('The "is_granted" criterion of a route variant requires the SecurityBundle to be installed and enabled.');
        }

        foreach ($route['criteria']['is_granted'] as $attribute) {
            if (false === ($this->isGranted)($attribute)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array{anchor: string, variables: string[], routes: array<string, array{criteria: array, defaults: array}>} $variants
     */
    private function switchRoute(Request $request, array $variants, string $name): void
    {
        // path variables stay as matched, the variants of a resource share them
        $variables = array_flip($variants['variables']);
        $params = $request->attributes->get('_route_params', []);
        unset($params['_route_variants']);

        foreach (array_diff_key($variants['routes'][$variants['anchor']]['defaults'], $variables) as $key => $value) {
            $request->attributes->remove($key);
            unset($params[$key]);
        }

        $defaults = array_diff_key($variants['routes'][$name]['defaults'], $variables);
        $route = $defaults['_canonical_route'] ?? $name;
        unset($defaults['_canonical_route']);

        $request->attributes->add($defaults);
        $request->attributes->set('_route', $route);

        unset($defaults['_controller'], $defaults['_query']);
        $request->attributes->set('_route_params', $defaults + $params);

        // a variant serving several formats gets the negotiated one, unless the route sets "_format"
        $formats = $variants['routes'][$name]['criteria']['formats'] ?? [];
        $request->setRequestFormat($request->attributes->get('_format') ?? ([] !== $formats ? $request->negotiateFormat($formats) : null));
    }
}
