<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\ActionLog;
use App\Models\ClinicalProfile;
use App\Models\DonorProfile;
use App\Models\RecipientProfile;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\Notifier;
use App\Services\SecurityLogger;
use App\Support\AccountStatus;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Laravel\Socialite\Facades\Socialite;

class GoogleAuthController extends Controller
{
    /** GET /api/oauth/google/status — frontend checks this before showing the Google button */
    public function status(): JsonResponse
    {
        return response()->json([
            'configured' => !empty(config('services.google.client_id')) && !empty(config('services.google.client_secret')),
        ]);
    }

    /**
     * Redirect to Google OAuth consent screen.
     * Frontend should redirect the browser to this URL.
     */
    public function redirect(Request $request)
    {
        if (!config('services.google.client_id')) {
            // If the browser is the navigator (not an XHR), bounce them back to login with a friendly toast
            if (!$request->wantsJson()) {
                $err = urlencode('Google sign-in is not yet configured on this server. Use email/password instead, or contact the administrator.');
                return redirect(config('services.frontend_url').'/?error='.$err);
            }
            return response()->json([
                'message'    => 'Google OAuth is not configured on this server.',
                'configured' => false,
            ], 503);
        }
        // What the user clicked: "Sign in with Google" or "Sign up with Google
        // as a donor / recipient / hospital". The role is chosen on OUR screen
        // before the redirect — never guessed from the Google profile afterwards.
        $data = $request->validate([
            'intent' => ['sometimes', Rule::in(['login', 'signup'])],
            'role'   => ['sometimes', Rule::in(['donor', 'recipient', 'hospital'])],
            'nonce'  => ['sometimes', 'string', 'regex:/^[A-Za-z0-9_-]{16,128}$/'],
        ]);

        $intent = $data['intent'] ?? 'login';
        $role   = $data['role'] ?? null;

        if ($intent === 'signup' && !$role) {
            $err = urlencode('Please choose whether you are registering as a donor, recipient or hospital.');
            return redirect(config('services.frontend_url').'/?error='.$err.'&register=1');
        }

        // Google round-trips `state` verbatim, so it is the only way to carry
        // our own context across the consent screen. It is ENCRYPTED rather than
        // merely encoded: the role decides what kind of account gets created, so
        // a user-editable value there would let someone pick their own role.
        $state = Crypt::encryptString(json_encode([
            'intent' => $intent,
            'role'   => $role,
            'nonce'  => $data['nonce'] ?? null,
            'iat'    => now()->timestamp,
        ]));

        return Socialite::driver('google')
            ->stateless()
            ->scopes(['openid', 'profile', 'email'])
            // `prompt=select_account` forces Google to show the account chooser every time,
            // even if the user is already signed into Google — so they can switch accounts.
            ->with(['prompt' => 'select_account', 'state' => $state])
            ->redirect();
    }

    /**
     * Read back the context we set before the consent screen.
     * Anything we cannot decrypt is treated as a plain login attempt.
     */
    private function readState(Request $request): array
    {
        $default = ['intent' => 'login', 'role' => null, 'nonce' => null];

        $raw = $request->get('state');
        if (!$raw) return $default;

        try {
            $payload = json_decode(Crypt::decryptString($raw), true) ?: [];
        } catch (\Throwable) {
            return $default;   // tampered or stale — fall back to login
        }

        // A consent round trip takes seconds; anything older than 15 minutes is
        // a replayed link rather than a live sign-in.
        if (($payload['iat'] ?? 0) < now()->subMinutes(15)->timestamp) {
            return $default;
        }

        return [
            'intent' => in_array($payload['intent'] ?? null, ['login', 'signup'], true) ? $payload['intent'] : 'login',
            'role'   => in_array($payload['role'] ?? null, ['donor', 'recipient', 'hospital'], true) ? $payload['role'] : null,
            'nonce'  => is_string($payload['nonce'] ?? null) ? $payload['nonce'] : null,
        ];
    }

    /**
     * Handle Google OAuth callback. Creates or finds the user and sends the
     * browser back to the frontend with a one-time code (see exchange()).
     */
    public function callback(Request $request)
    {
        // The user dismissed Google's consent screen (clicked Cancel) or Google
        // returned an error. Either way there is NO authorization `code` to
        // exchange. Calling Socialite anyway makes it POST an empty code to
        // Google, which replies "400 Bad Request: Missing required parameter:
        // code" — and that raw message used to surface to the user. Handle it
        // here instead, before any token exchange is attempted.
        if ($request->filled('error') || !$request->filled('code')) {
            // `access_denied` is a deliberate cancel, not a failure — send the
            // user quietly back to login with no alarming error toast. Any other
            // error (or a bare missing code) gets a single friendly message.
            if ($request->get('error') === 'access_denied' || !$request->filled('error')) {
                return redirect(config('services.frontend_url').'/');
            }
            $err = urlencode('Google sign-in was cancelled or could not be completed. Please try again.');
            return redirect(config('services.frontend_url').'/?error='.$err);
        }

        try {
            $googleUser = Socialite::driver('google')->stateless()->user();
        } catch (\Throwable $e) {
            // Log the real cause — otherwise it vanishes into a redirect URL and the
            // failure is impossible to diagnose from the server side.
            \Illuminate\Support\Facades\Log::error('Google OAuth callback failed', [
                'message' => $e->getMessage(),
                'exception' => get_class($e),
            ]);
            // Never leak Google's raw HTTP error to the user — the real cause is
            // in the log above. Show a single, friendly, actionable message.
            $err = urlencode('Google sign-in could not be completed. Please try again, or sign in with your email and password.');
            return redirect(config('services.frontend_url').'/?error='.$err);
        }

        // An address Google itself has not confirmed proves nothing about its owner.
        $claims = (array) ($googleUser->user ?? []);
        if (!$googleUser->getEmail() || in_array($claims['email_verified'] ?? $claims['verified_email'] ?? true, [false, 'false'], true)) {
            $err = urlencode('Google has not confirmed the email address of that account, so it cannot be used to sign in.');
            return redirect(config('services.frontend_url').'/?error='.$err);
        }

        $state  = $this->readState($request);
        $email  = strtolower(trim($googleUser->getEmail()));
        $isNew  = false;

        // Matching on google_id is the trustworthy path: that link was
        // established by a previous successful sign-in.
        $user = User::where('google_id', $googleUser->getId())->first();

        if (!$user) {
            $byEmail = User::where('email', $email)->first();

            if ($byEmail) {
                // Someone else's Google account already owns this record.
                if ($byEmail->google_id && $byEmail->google_id !== $googleUser->getId()) {
                    $err = urlencode('This email is already linked to a different Google account. Sign in with that account, or use your password.');
                    return redirect(config('services.frontend_url').'/?error='.$err);
                }

                // PRE-REGISTRATION TAKEOVER GUARD.
                //
                // Auto-linking Google to any account that merely shares the email
                // address assumes that address was proven. If an account was
                // created without proving it, linking here would sign the real
                // mailbox owner into a stranger's account - and the stranger's
                // password would keep working. So an unverified account must be
                // claimed with its password first; linking then happens on the
                // normal login path.
                if (!$byEmail->email_verified_at) {
                    $err = urlencode('An unverified account already exists for this email. Sign in with your password once to confirm it is yours, then Google sign-in will be linked automatically.');
                    return redirect(config('services.frontend_url').'/?error='.$err);
                }

                $user = $byEmail;
            }
        }

        // === NO ACCOUNT YET ===
        if (!$user) {
            if ($state['intent'] !== 'signup' || !$state['role']) {
                $err = urlencode('You do not have an account with this email. Please create an account first, then sign in with Google.');
                // `register=1` tells the frontend to drop the user straight on the Create-account screen.
                return redirect(config('services.frontend_url').'/?error='.$err.'&register=1');
            }

            $user  = $this->createFromGoogle($googleUser, $state['role']);
            $isNew = true;
        }

        // Link on first use. Deleted and banned accounts are left untouched here;
        // exchange() explains the block to the person who has just proved it is theirs.
        if (!$user->google_id) {
            $this->proveMailboxOwner($user);
            $user->google_id = $googleUser->getId();
            if (!$user->avatar) $user->avatar = $googleUser->getAvatar();
            $user->save();
        }

        // The sign-in is finished by the page, not by this address. What goes in
        // the URL is a code that works once, for two minutes, and only for the
        // browser that started the sign-in (it holds the matching nonce). A token
        // here would stay in the browser history, and a link carrying somebody
        // else's token would sign whoever opened it into that person's account.
        if (!$state['nonce']) {
            $err = urlencode('Google sign-in could not be completed. Please start again from the sign-in page.');
            return redirect(config('services.frontend_url').'/?error='.$err);
        }
        $code = $this->issueCode($user, $state['nonce'], $isNew);

        return redirect(config('services.frontend_url').'/?'.http_build_query(['google_code' => $code]));
    }

    private function issueCode(User $user, string $nonce, bool $isNew, int $ttl = 120): string
    {
        $code = Str::random(64);
        Cache::put('oauth:code:'.hash('sha256', $code), [
            'user_id' => $user->id,
            'nonce'   => hash('sha256', $nonce),
            'setup'   => $isNew,
        ], $ttl);

        return $code;
    }

    /**
     * POST /api/oauth/google/exchange  { code, nonce, restore? }
     *
     * Turns the one-time code from callback() into a signed-in session, with the
     * same checks and the same answers as a password sign-in: banned and deleted
     * accounts are refused with the details, and two-factor still applies.
     *
     * `restore` brings back an account its owner deleted. Accounts made with
     * Google have no password, so the password restore form cannot help them.
     */
    public function exchange(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code'    => ['required', 'string', 'size:64'],
            'nonce'   => ['required', 'string', 'max:128'],
            'restore' => ['sometimes', 'boolean'],
        ]);

        $entry = Cache::pull('oauth:code:'.hash('sha256', $data['code']));
        $user  = $entry ? User::find($entry['user_id']) : null;

        if (!$user || !hash_equals($entry['nonce'], hash('sha256', $data['nonce']))) {
            return response()->json(['message' => 'This sign-in link has expired or was already used. Please sign in with Google again.'], 422);
        }

        $recoverable = $user->is_deleted && !$user->banned && AccountStatus::selfDeleted($user) && $user->recovery_deadline?->isFuture();
        if ($recoverable && !empty($data['restore'])) {
            AccountStatus::liftDeletion($user);
            ActivityLogger::logAction($user->id, 'account_restored', 'User restored their self-deleted account with Google');
        }

        if ($blocked = AccountStatus::blocked($user)) {
            if ($recoverable) {
                $blocked->setData($blocked->getData(true) + ['restore_code' => $this->issueCode($user, $data['nonce'], false, 600)]);
            }
            return $blocked;
        }

        if ($user->two_factor_enabled) {
            ActivityLogger::logAction($user->id, '2fa_challenge_issued', '2FA challenge issued (Google)');
            return response()->json(TwoFactorController::issueLoginChallenge($user));
        }

        $user->update(['last_login_at' => now(), 'last_login_ip' => $request->ip()]);
        $token = $user->createToken('google_auth_token')->plainTextToken;
        SecurityLogger::recordLogin($user, $request, '_google');

        return response()->json([
            'user' => app(AuthController::class)->userResource($user->load(['hospitalProfile', 'donorProfile', 'recipientProfile', 'clinicalProfile', 'documents'])),
            'token' => $token,
            'token_type' => 'Bearer',
            // A brand-new account still has to finish its profile.
            'setup' => (bool) $entry['setup'],
        ]);
    }

    /**
     * Google has just proved who owns this mailbox. Did whoever made the account?
     *
     * Registration does not demand it, so someone could register with another
     * person's Gmail address, choose a password, and wait: the owner's first
     * Google sign-in would land in that account while the stranger's password
     * kept working. Unless the mailbox was proven before (an emailed link, reset
     * code or two-factor code was used), the old password and sessions end here.
     */
    private function proveMailboxOwner(User $user): void
    {
        // Staff accounts are made by their hospital, not by whoever typed the address.
        if (!$user->password || !in_array($user->role, ['donor', 'recipient', 'hospital'], true)) return;

        $proven = $user->two_factor_enabled || ActionLog::where('user_id', $user->id)
            ->whereIn('action_type', ['email_verified', 'password_reset'])->exists();
        if ($proven) return;

        $user->password = null;
        $user->tokens()->delete();
        ActivityLogger::logAction($user->id, 'google_linked', 'Google linked; unproven password and sessions removed', [], $user->id);
        Notifier::persistent($user->id, 'info', 'Google sign-in linked',
            'Your account now signs in with Google. For your safety the earlier password was removed. To use a password as well, choose a new one with "Forgot password" on the sign-in page.');
    }

    /**
     * Create an account from a Google profile.
     *
     * Mirrors AuthController::register exactly - same status, same unique_id
     * scheme, same role profiles - so a Google-created account is
     * indistinguishable downstream from an email/password one. The differences
     * are deliberate and limited to two things:
     *
     *   - No password. The account is reachable only through Google until the
     *     user sets one; the column is nullable for exactly this case.
     *   - email_verified_at is set, because Google has already proven the user
     *     controls this mailbox. Mailing them a code to confirm an address
     *     Google just vouched for verifies nothing and only adds friction.
     *
     * What is NOT skipped: hospitals still land on `pending` with no profile, so
     * the licence and registration documents still go to the super admin for
     * review. Google proves an email address; it says nothing about whether
     * someone may operate a transplant centre.
     */
    private function createFromGoogle($googleUser, string $role): User
    {
        $user = User::create([
            'name'                  => $googleUser->getName() ?: ($googleUser->getNickname() ?: 'New User'),
            'email'                 => strtolower(trim($googleUser->getEmail())),
            'password'              => null,
            'role'                  => $role,
            'status'                => $role === 'hospital' ? 'pending' : 'registered',
            'registration_type'     => $role === 'hospital' ? 'hospital_request' : 'user_self',
            // Hospitals signing up through Google have not supplied their
            // registration number or licence yet - HospitalRegistrationForm
            // collects those next - so this is false for every role here.
            'registration_complete' => false,
            'email_verified_at'     => now(),
            'google_id'             => $googleUser->getId(),
            'avatar'                => $googleUser->getAvatar(),
            'two_factor_enabled'    => false,
        ]);

        $prefix = match ($role) {
            'donor'     => 'DON',
            'recipient' => 'REC',
            'hospital'  => 'HOS',
            default     => 'USR',
        };
        $user->update([
            'unique_id' => $prefix.'-'.date('Y').'-'.str_pad($user->id, 4, '0', STR_PAD_LEFT),
        ]);

        $user->assignRole($role);

        if ($role === 'donor') {
            DonorProfile::create(['user_id' => $user->id]);
            ClinicalProfile::create(['user_id' => $user->id]);
        } elseif ($role === 'recipient') {
            RecipientProfile::create(['user_id' => $user->id]);
            ClinicalProfile::create(['user_id' => $user->id]);
        }
        // Hospitals get no HospitalProfile yet - it is created when they submit
        // the registration form, which is what the super admin then reviews.

        ActivityLogger::logActivity(
            type: $role.'_registered',
            title: ucfirst($role).' registered',
            description: $user->name.' ('.$user->email.') signed up with Google as '.$role,
            extra: ['user_id' => $user->id, 'actor_id' => $user->id]
        );
        ActivityLogger::logAction($user->id, 'register_google', 'New '.$role.' registration via Google');

        if ($role === 'hospital') {
            \Illuminate\Support\Facades\Cache::forget('hospitals:overview:v1');
        }

        return $user;
    }
}
