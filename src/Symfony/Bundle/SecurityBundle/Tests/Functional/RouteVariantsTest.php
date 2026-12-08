<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\SecurityBundle\Tests\Functional;

use Symfony\Component\HttpFoundation\Response;

class RouteVariantsTest extends AbstractWebTestCase
{
    public function testVariantPickedForTheAuthenticatedUser()
    {
        $client = $this->createClient(['test_case' => 'RouteVariants', 'root_config' => 'config.yml']);

        $client->request('GET', '/products/42');
        $this->assertSame('public 42', $client->getResponse()->getContent());

        $client->request('GET', '/products/42', server: ['PHP_AUTH_USER' => 'user', 'PHP_AUTH_PW' => 'test']);
        $this->assertSame('public 42', $client->getResponse()->getContent());

        $client->request('GET', '/products/42', server: ['PHP_AUTH_USER' => 'admin', 'PHP_AUTH_PW' => 'test']);
        $this->assertSame('admin 42', $client->getResponse()->getContent());
    }

    public function testNoVariantGranted()
    {
        $client = $this->createClient(['test_case' => 'RouteVariants', 'root_config' => 'config.yml']);

        $client->request('GET', '/report', server: ['PHP_AUTH_USER' => 'user', 'PHP_AUTH_PW' => 'test']);
        $this->assertSame(403, $client->getResponse()->getStatusCode());
    }
}

class RouteVariantsController
{
    public function public(?string $id = null): Response
    {
        return new Response('public '.$id);
    }

    public function admin(?string $id = null): Response
    {
        return new Response('admin '.$id);
    }
}
