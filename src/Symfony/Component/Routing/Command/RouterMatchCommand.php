<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Routing\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\ExpressionLanguage\ExpressionFunctionProviderInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\EventListener\RouteVariantListener;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Routing\Exception\InvalidArgumentException;
use Symfony\Component\Routing\Matcher\TraceableUrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Routing\RouteVariants;

/**
 * A console command to test route matching.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 *
 * @final
 */
#[AsCommand(name: 'router:match', description: 'Help debug routes by simulating a path info match')]
class RouterMatchCommand extends Command
{
    /**
     * @param iterable<mixed, ExpressionFunctionProviderInterface> $expressionLanguageProviders
     */
    public function __construct(
        private RouterInterface $router,
        private iterable $expressionLanguageProviders = [],
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setDefinition([
                new InputArgument('path_info', InputArgument::REQUIRED, 'A path info'),
                new InputOption('method', null, InputOption::VALUE_REQUIRED, 'Set the HTTP method'),
                new InputOption('scheme', null, InputOption::VALUE_REQUIRED, 'Set the URI scheme (usually http or https)'),
                new InputOption('host', null, InputOption::VALUE_REQUIRED, 'Set the URI host'),
                new InputOption('query', null, InputOption::VALUE_REQUIRED, 'Set the query string'),
                new InputOption('header', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Set a request header, as "Name: value"'),
                new InputOption('grant', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Consider an attribute granted to the user when picking a route variant'),
            ])
            ->setHelp(<<<'EOF'
                The <info>%command.name%</info> shows which routes match a given request and which don't and for what reason:

                  <info>%command.invocation% /foo</info>

                or

                  <info>%command.invocation% /foo --method POST --scheme https --host symfony.com --verbose</info>

                Use the <comment>--query</comment> option to simulate the query string of the request:

                  <info>%command.invocation% /foo --query "page=products"</info>

                When the matching route has variants, it also shows the one that serves the request:

                  <info>%command.invocation% /products/42 --header "Accept: application/json" --grant ROLE_ADMIN</info>

                EOF
            )
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $context = $this->router->getContext();
        if (null !== $method = $input->getOption('method')) {
            $context->setMethod($method);
        }
        if (null !== $scheme = $input->getOption('scheme')) {
            $context->setScheme($scheme);
        }
        if (null !== $host = $input->getOption('host')) {
            $context->setHost($host);
        }
        if (null !== $query = $input->getOption('query')) {
            $context->setQueryString(ltrim($query, '?'));
        }

        $matcher = new TraceableUrlMatcher($this->router->getRouteCollection(), $context);
        foreach ($this->expressionLanguageProviders as $provider) {
            $matcher->addExpressionLanguageProvider($provider);
        }

        $request = null;
        if (class_exists(Request::class)) {
            $request = $this->createRequest($context, $input->getArgument('path_info'), $input->getOption('header'));
            $traces = $matcher->getTracesForRequest($request);
        } else {
            $traces = $matcher->getTraces($input->getArgument('path_info'));
        }

        $io->newLine();

        $matches = false;
        foreach ($traces as $trace) {
            if (TraceableUrlMatcher::ROUTE_ALMOST_MATCHES == $trace['level']) {
                $io->text(\sprintf('Route <info>"%s"</> almost matches but %s', $trace['name'], lcfirst($trace['log'])));
            } elseif (TraceableUrlMatcher::ROUTE_MATCHES == $trace['level']) {
                $io->success(\sprintf('Route "%s" matches', $trace['name']));

                $name = $trace['name'];
                $variants = $this->router->getRouteCollection()->get($name)?->getDefault(RouteVariants::DEFAULT);

                if (null !== $variants) {
                    $name = $this->selectVariant($io, $request, $variants, $input->getOption('grant'));
                }
                if (null === $name) {
                    return 1;
                }

                $routerDebugCommand = $this->getApplication()->find('debug:router');
                $routerDebugCommand->run(new ArrayInput(['name' => $name]), $output);

                $matches = true;
            } elseif ($input->getOption('verbose')) {
                $io->text(\sprintf('Route "%s" does not match: %s', $trace['name'], $trace['log']));
            }
        }

        if (!$matches) {
            $io->error(\sprintf('None of the routes match the path "%s"', $input->getArgument('path_info')));

            return 1;
        }

        return 0;
    }

    /**
     * @param string[] $headers
     */
    private function createRequest(RequestContext $context, string $pathInfo, array $headers): Request
    {
        $uri = $context->getScheme().'://'.$context->getHost().$context->getBaseUrl().$pathInfo;
        if ('' !== $queryString = $context->getQueryString()) {
            $uri .= '?'.$queryString;
        }

        $request = Request::create($uri, $context->getMethod(), $context->getParameters(), [], [], [
            'SCRIPT_FILENAME' => $context->getBaseUrl(),
            'SCRIPT_NAME' => $context->getBaseUrl(),
        ]);

        foreach ($headers as $header) {
            if (false === str_contains($header, ':')) {
                throw new InvalidArgumentException(\sprintf('The header "%s" must be given as "Name: value".', $header));
            }

            [$name, $value] = explode(':', $header, 2);
            $request->headers->set(trim($name), trim($value));
        }

        return $request;
    }

    /**
     * @param string[] $grants
     */
    private function selectVariant(SymfonyStyle $io, ?Request $request, array $variants, array $grants): ?string
    {
        if (null === $request || false === class_exists(RouteVariantListener::class)) {
            $io->note('Picking the variant of a route requires the HttpFoundation and HttpKernel components.');

            return $variants['anchor'];
        }

        try {
            $name = (new RouteVariantListener(static fn (string $attribute) => \in_array($attribute, $grants, true)))->select($request, $variants['routes']);
        } catch (HttpExceptionInterface $e) {
            $io->error(\sprintf('None of its variants serves the request (%d): %s', $e->getStatusCode(), $e->getMessage()));

            return null;
        }

        $io->success(\sprintf('Variant "%s" serves the request', $name));

        return $name;
    }
}

if (!class_exists('Symfony\Bundle\FrameworkBundle\Command\RouterMatchCommand', false)) {
    class_alias(RouterMatchCommand::class, 'Symfony\Bundle\FrameworkBundle\Command\RouterMatchCommand');
}
