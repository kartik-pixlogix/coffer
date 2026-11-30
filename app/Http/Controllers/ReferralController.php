<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Accountant\Referrals;
use Illuminate\Http\RedirectResponse;

/**
 * A CA's referral link (D184): a known accountant's code is kept in a cookie for 30 days and
 * the visitor goes on to sign up; an unknown code just goes to sign-up.
 */
final class ReferralController extends Controller
{
    public function __invoke(string $code, Referrals $referrals): RedirectResponse
    {
        $redirect = redirect()->route('register');

        return $referrals->referrer($code) === null
            ? $redirect
            : $redirect->withCookie(cookie(Referrals::COOKIE, $code, 60 * 24 * 30, httpOnly: true, sameSite: 'lax'));
    }
}
