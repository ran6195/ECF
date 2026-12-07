<?php

declare(strict_types=1);

namespace Ecf\Middleware;

use Ecf\Models\User;
use Ecf\Support\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as Handler;
use Slim\Psr7\Response as SlimResponse;
use Slim\Routing\RouteContext;

/**
 * Limita le rotte /api/forms/{id}/... ai form assegnati all'utente (tabella form_user).
 * Va eseguito DOPO AuthMiddleware, che mette l'utente nella richiesta.
 *
 * Unico punto di controllo per dettaglio, modifica, invii, export, file e import:
 * così una nuova rotta sotto /api/forms/{id} è protetta automaticamente.
 * Risponde 404 (e non 403) per non rivelare l'esistenza di form altrui.
 */
final class FormAccessMiddleware implements MiddlewareInterface
{
    public function process(Request $request, Handler $handler): ResponseInterface
    {
        $user = $request->getAttribute('user');
        $route = RouteContext::fromRequest($request)->getRoute();
        $formId = $route?->getArgument('id');

        if ($user instanceof User && $formId !== null && !$user->canAccessForm((int) $formId)) {
            return Response::error(new SlimResponse(), 'Form non trovato.', 404);
        }

        return $handler->handle($request);
    }
}
