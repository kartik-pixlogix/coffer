<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Enums\CompanyRole;
use App\Support\CurrentCompany;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * The Accountant role is read-only by construction (D181): whatever the matrix says, a
 * company route that would change something is refused before it runs, so a mistake in one
 * controller's checks can't let an accountant post, edit or delete. They keep their own
 * notifications, the company switcher and access requests; their own account (profile,
 * password, 2FA) isn't a company route.
 */
final class EnsureRoleCanWrite
{
    /** Route names an accountant may still post to. */
    private const array ALLOWED = ['notifications.*', 'settings.notifications*', 'companies.switch', 'access-requests.*', 'privacy.*'];

    public function __construct(private readonly CurrentCompany $current) {}

    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();

        if ($this->current->role() !== CompanyRole::Accountant || $request->isMethodSafe() || $route === null
            || ! in_array('company', $route->gatherMiddleware(), true)
            || Str::is(self::ALLOWED, (string) $route->getName())) {
            return $next($request);
        }

        abort(403, 'Accountants can see and export the books, not change them.');
    }
}
