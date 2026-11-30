<?php

declare(strict_types=1);

namespace App\Services\Accountant;

use App\Enums\CompanyRole;
use App\Models\Membership;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * CA referrals (D184). An accountant has a link (/r/{code}); someone who signs up through it
 * gets their new workspace marked as referred by that accountant, and its first paid plan
 * gets the referral discount (a Stripe coupon, BILLING_REFERRAL_COUPON) at checkout. The
 * code lives in a cookie for 30 days, so signing up later still counts.
 */
final class Referrals
{
    public const string COOKIE = 'coffer_ref';

    /** The accountant's referral link, minting their code on first use. */
    public function link(User $user): string
    {
        if ($user->referral_code === null) {
            do {
                $code = Str::lower(Str::random(10));
            } while (User::query()->where('referral_code', $code)->exists());

            $user->forceFill(['referral_code' => $code])->save();
        }

        return route('referrals.show', $user->referral_code);
    }

    /** The accountant a code belongs to, if they are one. */
    public function referrer(?string $code): ?User
    {
        if ($code === null || preg_match('/^[a-z0-9]{10}$/', $code) !== 1) {
            return null;
        }

        $user = User::query()->where('referral_code', $code)->first();

        return $user !== null && Membership::query()->where('user_id', $user->id)->where('role', CompanyRole::Accountant->value)->exists() ? $user : null;
    }

    /** Marks a new workspace as referred, from the cookie, unless its owner is the referrer. */
    public function attach(Workspace $workspace, Request $request): void
    {
        $code = $request->cookie(self::COOKIE);
        $referrer = $this->referrer(is_string($code) ? $code : null);

        if ($referrer !== null && $referrer->id !== $workspace->owner_id && $workspace->referred_by === null) {
            $workspace->forceFill(['referred_by' => $referrer->id])->save();
        }
    }

    /** The Stripe coupon a referred workspace's first checkout gets, if any. */
    public function coupon(Workspace $workspace): ?string
    {
        $coupon = config('billing.referral_coupon');

        return $workspace->referred_by !== null && is_string($coupon) && $coupon !== '' && ! $workspace->subscriptions()->exists() ? $coupon : null;
    }
}
