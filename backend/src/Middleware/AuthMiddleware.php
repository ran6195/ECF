<?php

declare(strict_types=1);

namespace Ecf\Middleware;

use Ecf\Models\User;
use Ecf\Services\Auditor;
use Ecf\Support\Jwt;
use Ecf\Support\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as Handler;
use Slim\Psr7\Response as SlimResponse;

/**
 * Protegge le rotte admin: richiede un JWT valido in "Authorization: Bearer",
 * verifica lo stato reale dell'utente su DB (is_active + token_version) per
 * garantire revoca immediata di sessioni/ruoli, e opzionalmente controlla una
 * capability specifica (403 se mancante).
 *
 * Espone i claim in "auth" e il model Eloquent User in "user".
 */
final class AuthMiddleware implements MiddlewareInterface
{
    public function __construct(private readonly ?string $requiredCapability = null)
    {
    }

    public function process(Request $request, Handler $handler): ResponseInterface
    {
        $user = $request->getAttribute('user');

        if (!$user instanceof User) {
            $header = $request->getHeaderLine('Authorization');

            // Fallback: alcuni server Apache/CGI rimuovono l'header Authorization
            // dalla request PSR-7. Lo recuperiamo da $_SERVER (popolato via .htaccess).
            if ($header === '') {
                $server = $request->getServerParams();
                $header = $server['HTTP_AUTHORIZATION']
                    ?? $server['REDIRECT_HTTP_AUTHORIZATION']
                    ?? '';
            }

            if (!preg_match('/^Bearer\s+(.+)$/i', $header, $m)) {
                return Response::error(new SlimResponse(), 'Token mancante.', 401);
            }

            $claims = Jwt::verify(trim($m[1]));

            if ($claims === null || !isset($claims['sub'])) {
                return Response::error(new SlimResponse(), 'Token non valido o scaduto.', 401);
            }

            $user = User::find((int) $claims['sub']);

            if ($user === null || !$user->is_active) {
                return Response::error(new SlimResponse(), 'Account non valido o disattivato.', 401);
            }

            // Controllo token_version: se l'utente cambia password, viene degradato o
            // disattivato, tutti i JWT emessi in precedenza decadono all'istante.
            $tokenVersion = isset($claims['tv']) ? (int) $claims['tv'] : 0;
            if ($tokenVersion !== (int) $user->token_version) {
                return Response::error(new SlimResponse(), 'Sessione invalidata. Effettua di nuovo il login.', 401);
            }

            $request = $request
                ->withAttribute('auth', $claims)
                ->withAttribute('user', $user);

            Auditor::instance()->setUser($user);
        }

        if ($this->requiredCapability !== null && !$user->hasCapability($this->requiredCapability)) {
            return Response::error(
                new SlimResponse(),
                'Permessi insufficienti per questa operazione.',
                403
            );
        }

        return $handler->handle($request);
    }
}
