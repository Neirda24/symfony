<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Routing\Tests\Command;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Routing\Command\RouterMatchCommand;
use Symfony\Component\Routing\Exception\InvalidArgumentException;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Routing\RouteVariants;

class RouterMatchCommandTest extends TestCase
{
    public function testWithMatchPath()
    {
        $tester = $this->createCommandTester();
        $ret = $tester->execute(['path_info' => '/foo', 'foo'], ['decorated' => false]);

        $this->assertEquals(0, $ret, 'Returns 0 in case of success');
        $this->assertStringContainsString('Route "foo" matches', $tester->getDisplay());
        $this->assertStringContainsString('debug:router called with "foo"', $tester->getDisplay());
    }

    public function testWithNotMatchPath()
    {
        $tester = $this->createCommandTester();
        $ret = $tester->execute(['path_info' => '/test', 'foo'], ['decorated' => false]);

        $this->assertEquals(1, $ret, 'Returns 1 in case of failure');
        $this->assertStringContainsString('None of the routes match the path "/test"', $tester->getDisplay());
    }

    #[TestWith(['page=products'])]
    #[TestWith(['?page=products'])]
    public function testWithQuery(string $query)
    {
        $tester = $this->createCommandTester();
        $ret = $tester->execute(['path_info' => '/products', '--query' => $query], ['decorated' => false]);

        $this->assertSame(0, $ret);
        $this->assertStringContainsString('Route "products" matches', $tester->getDisplay());
    }

    public function testWithoutQuery()
    {
        $tester = $this->createCommandTester();
        $ret = $tester->execute(['path_info' => '/products'], ['decorated' => false]);

        $this->assertSame(1, $ret);
        $this->assertStringContainsString('None of the routes match the path "/products"', $tester->getDisplay());
    }

    public function testWithQueryInRequestCondition()
    {
        $routes = new RouteCollection();
        $routes->add('products', (new Route('/products'))->setCondition('request.query.get("page") === "products"'));

        $tester = $this->createCommandTester($routes);
        $ret = $tester->execute(['path_info' => '/products', '--query' => 'page=products'], ['decorated' => false]);

        $this->assertSame(0, $ret);
        $this->assertStringContainsString('Route "products" matches', $tester->getDisplay());
    }

    public function testVariantServingTheRequest()
    {
        $tester = $this->createCommandTester($this->getVariantRoutes());
        $ret = $tester->execute(['path_info' => '/products/42', '--header' => ['Accept: application/json']], ['decorated' => false]);

        $this->assertSame(0, $ret);
        $this->assertStringContainsString('Route "product_html" matches', $tester->getDisplay());
        $this->assertStringContainsString('Variant "product_json" serves the request', $tester->getDisplay());
        $this->assertStringContainsString('debug:router called with "product_json"', $tester->getDisplay());
    }

    public function testVariantGrantedToTheUser()
    {
        $tester = $this->createCommandTester($this->getVariantRoutes());
        $tester->execute(['path_info' => '/products/42', '--grant' => ['ROLE_ADMIN']], ['decorated' => false]);

        $this->assertStringContainsString('Variant "product_admin" serves the request', $tester->getDisplay());
    }

    public function testNoVariantServingTheRequest()
    {
        $tester = $this->createCommandTester($this->getVariantRoutes());
        $ret = $tester->execute(['path_info' => '/products/42', '--header' => ['Accept: application/xml']], ['decorated' => false]);

        $this->assertSame(1, $ret);
        $this->assertStringContainsString('None of its variants serves the request (406)', $tester->getDisplay());
    }

    public function testInvalidHeader()
    {
        $tester = $this->createCommandTester();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The header "Accept" must be given as "Name: value".');

        $tester->execute(['path_info' => '/foo', '--header' => ['Accept']]);
    }

    private function getVariantRoutes(): RouteCollection
    {
        $routes = new RouteCollection();
        $routes->add('product_html', new Route('/products/{id}', options: ['variant' => ['formats' => 'html']]));
        $routes->add('product_json', new Route('/products/{id}', options: ['variant' => ['formats' => 'json']]));
        $routes->add('product_admin', new Route('/products/{id}', options: ['variant' => ['formats' => 'html', 'is_granted' => 'ROLE_ADMIN']]));

        return RouteVariants::group($routes);
    }

    private function createCommandTester(?RouteCollection $routes = null): CommandTester
    {
        $application = new Application();
        $application->addCommand(new RouterMatchCommand($this->getRouter($routes)));
        $application->addCommand(new RouterDebugCommandStub());

        return new CommandTester($application->find('router:match'));
    }

    private function getRouter(?RouteCollection $routeCollection = null)
    {
        if (null === $routeCollection) {
            $routeCollection = new RouteCollection();
            $routeCollection->add('foo', new Route('foo'));
            $routeCollection->add('products', (new Route('/products'))->setCondition('context.getQueryString() === "page=products"'));
        }
        $requestContext = new RequestContext();
        $router = $this->createStub(RouterInterface::class);
        $router
            ->method('getRouteCollection')
            ->willReturn($routeCollection);
        $router
            ->method('getContext')
            ->willReturn($requestContext);

        return $router;
    }
}

#[AsCommand(name: 'debug:router')]
class RouterDebugCommandStub extends Command
{
    protected function configure(): void
    {
        $this->addArgument('name', InputArgument::OPTIONAL);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln(\sprintf('debug:router called with "%s"', $input->getArgument('name')));

        return 0;
    }
}
