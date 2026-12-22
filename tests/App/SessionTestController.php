<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\App;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class SessionTestController
{
    #[Route('/session/write/{value}', name: 'app_session_write', methods: ['GET'])]
    public function write(Request $request, string $value): Response
    {
        $request->getSession()->set('value', $value);

        return new Response('written');
    }

    #[Route('/session/read', name: 'app_session_read', methods: ['GET'])]
    public function read(Request $request): Response
    {
        return new Response((string) ($request->getSession()->get('value') ?? 'empty'));
    }

    #[Route('/session/migrate', name: 'app_session_migrate', methods: ['GET'])]
    public function migrate(Request $request): Response
    {
        $session = $request->getSession();
        $session->set('value', 'before-migrate');
        $session->migrate();
        $session->set('value', 'after-migrate');

        return new Response('migrated');
    }
}
