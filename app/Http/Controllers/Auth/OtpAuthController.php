<?php

namespace App\Http\Controllers\Auth;

use App\Actions\Teams\CreateTeam;
use App\Models\OtpChallenge;
use App\Models\TeamInvitation;
use App\Models\User;
use App\Services\OtpService;
use App\Support\PhoneNumber;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class OtpAuthController
{
    public function __construct(private OtpService $otp, private CreateTeam $createTeam) {}

    public function showLogin(Request $request): View
    {
        return view('pages::auth.login', [
            'teamInvitation' => $this->teamInvitation($request),
            'invitationCode' => $request->query('invitation'),
        ]);
    }

    public function requestLoginOtp(Request $request): RedirectResponse
    {
        $phone = PhoneNumber::normalize((string) $request->input('phone'));

        Validator::make(['phone' => $phone], [
            'phone' => ['required', 'string', 'regex:/^09\d{9}$/'],
        ], [
            'phone.regex' => 'شماره موبایل معتبر وارد کنید (مثال: ۰۹۱۲۱۲۳۴۵۶۷).',
            'phone.required' => 'شماره موبایل را وارد کنید.',
        ])->validate();

        $this->hitRateLimit($request, $phone);

        $user = User::where('phone', $phone)->first();

        if ($user) {
            $this->startChallenge($request, $phone, 'login', null, $request->input('invitation'));
        } else {
            $this->startChallenge($request, $phone, 'register', null, $request->input('invitation'));
        }

        return redirect()->route('otp.verify', array_filter([
            'invitation' => $request->query('invitation'),
        ]));
    }

    public function showWelcome(Request $request): View|RedirectResponse
    {
        if (! Auth::check()) {
            return redirect()->route('login');
        }

        $user = $request->user();
        $completed = (bool) $request->session()->get('welcome_completed', false);

        return view('pages::auth.welcome', [
            'user' => $user,
            'completed' => $completed,
            'invitationCode' => $request->query('invitation'),
            'teamInvitation' => $this->teamInvitation($request),
        ]);
    }

    public function completeWelcome(Request $request): RedirectResponse
    {
        if (! Auth::check()) {
            return redirect()->route('login');
        }

        $validated = Validator::make($request->all(), [
            'name' => ['required', 'string', 'max:100'],
        ], [
            'name.required' => 'چه اسمی صدایت کنیم؟ نام دلخواهت را بنویس.',
            'name.max' => 'نام دلخواه نباید بیشتر از ۱۰۰ کاراکتر باشد.',
        ])->validate();

        $user = $request->user();
        $name = trim($validated['name']);
        $user->forceFill(['name' => $name])->save();

        if ($user->currentTeam?->is_personal && $user->currentTeam->name === 'میزکار شخصی') {
            $user->currentTeam->update(['name' => 'میزکار '.$name]);
        }

        $request->session()->put('welcome_completed', true);
        $request->session()->forget('welcome_new_user');

        return redirect()->route('welcome.onboarding', array_filter([
            'invitation' => $request->input('invitation') ?: $request->query('invitation'),
        ]));
    }

    public function showRegister(Request $request): View
    {
        return view('pages::auth.register', [
            'teamInvitation' => $this->teamInvitation($request),
            'invitationCode' => $request->query('invitation'),
        ]);
    }

    public function requestRegisterOtp(Request $request): RedirectResponse
    {
        $phone = PhoneNumber::normalize((string) $request->input('phone'));

        Validator::make(['phone' => $phone], [
            'phone' => ['required', 'string', 'regex:/^09\d{9}$/'],
        ], [
            'phone.regex' => 'شماره موبایل معتبر وارد کنید (مثال: ۰۹۱۲۱۲۳۴۵۶۷).',
            'phone.required' => 'شماره موبایل را وارد کنید.',
        ])->validate();

        $this->hitRateLimit($request, $phone);

        $validated = Validator::make([
            'name' => $request->input('name'),
            'phone' => $phone,
        ], [
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', 'unique:users,phone'],
        ], [
            'phone.unique' => 'این شماره موبایل قبلاً ثبت شده است. وارد شوید.',
        ])->validate();

        $this->startChallenge($request, $phone, 'register', $validated['name'], $request->input('invitation'));

        return redirect()->route('otp.verify', array_filter([
            'invitation' => $request->query('invitation'),
        ]));
    }

    public function showVerify(Request $request): View|RedirectResponse
    {
        $pending = $request->session()->get('otp_session');

        if (! is_array($pending) || empty($pending['phone']) || empty($pending['challenge_id'])) {
            return redirect()->route($request->session()->get('otp_last_page', 'login'));
        }

        $exposedCode = config('kada.otp.expose_code')
            ? $request->session()->get('otp_exposed_code')
            : null;

        return view('pages::auth.verify-otp', [
            'phone' => $pending['phone'],
            'purpose' => $pending['purpose'],
            'teamInvitation' => $this->teamInvitationFromCode($pending['invitation'] ?? $request->query('invitation')),
            'invitationCode' => $pending['invitation'] ?? $request->query('invitation'),
            'exposedCode' => $exposedCode,
        ]);
    }

    public function verifyOtp(Request $request): RedirectResponse
    {
        $request->merge([
            'code' => PhoneNumber::normalizeDigits((string) $request->input('code')),
        ]);

        Validator::make($request->all(), [
            'code' => ['required', 'string', 'digits:'.(int) config('kada.otp.length', 6)],
        ], [
            'code.required' => 'کد تأیید را وارد کنید.',
            'code.digits' => 'کد تأیید باید '.(int) config('kada.otp.length', 6).' رقم باشد.',
        ])->validate();

        $pending = $request->session()->get('otp_session');

        if (! is_array($pending) || ! is_int($pending['challenge_id'] ?? null)) {
            return redirect()->route('login');
        }

        $challenge = OtpChallenge::find($pending['challenge_id']);

        if (! $challenge) {
            return redirect()->route('login')->withErrors(['code' => 'درخواست کد معتبر نیست. دوباره تلاش کنید.']);
        }

        if (! $this->otp->verify($challenge, $request->input('code'), $pending['phone'], $pending['purpose'])) {
            throw ValidationException::withMessages([
                'code' => 'کد تأیید نادرست است. دوباره تلاش کنید.',
            ]);
        }

        $phone = $pending['phone'];
        $user = null;
        $newUserFlow = false;

        if ($pending['purpose'] === 'register') {
            $challengeName = trim((string) ($challenge->name ?? ''));
            $newUserFlow = $challengeName === '';

            $user = DB::transaction(function () use ($phone, $challengeName, $newUserFlow) {
                $user = User::create([
                    'name' => $challengeName !== '' ? $challengeName : 'همسفر تازه',
                    'phone' => $phone,
                ]);

                $this->createTeam->handle(
                    $user,
                    $newUserFlow ? 'میزکار شخصی' : $user->name."'s Team",
                    isPersonal: true,
                );

                return $user->fresh();
            });
        } else {
            $user = User::where('phone', $phone)->first();
        }

        if (! $user) {
            throw ValidationException::withMessages([
                'code' => 'حساب کاربری پیدا نشد.',
            ]);
        }

        $invitation = $pending['invitation'] ?? null;

        Auth::login($user, true);
        $request->session()->regenerate();
        $request->session()->forget(['otp_session', 'otp_exposed_code', 'otp_last_page', 'welcome_completed']);

        $team = $user->currentTeam ?? $user->personalTeam() ?? $user->teams()->first();

        if (! $team) {
            throw ValidationException::withMessages([
                'code' => 'تیم پیش‌فرض کاربر پیدا نشد.',
            ]);
        }

        $user->switchTeam($team);

        if ($newUserFlow) {
            $request->session()->put('welcome_new_user', true);

            return redirect()->route('welcome.onboarding', array_filter([
                'invitation' => $invitation,
            ]));
        }

        return redirect()->intended(route('khoneh', [
            'current_team' => $team->uuid,
        ]));
    }

    public function resend(Request $request): RedirectResponse
    {
        $pending = $request->session()->get('otp_session');

        if (! is_array($pending) || empty($pending['phone']) || ! is_int($pending['challenge_id'] ?? null)) {
            return redirect()->route('login');
        }

        $phone = $pending['phone'];
        $this->hitRateLimit($request, $phone);
        $challenge = OtpChallenge::find($pending['challenge_id']);

        $this->startChallenge(
            $request,
            $phone,
            $pending['purpose'],
            $challenge?->name,
            $pending['invitation'] ?? $request->query('invitation'),
        );

        return redirect()->route('otp.verify', array_filter([
            'invitation' => $pending['invitation'] ?? $request->query('invitation'),
        ]))->with('status', 'کد تأیید جدید ارسال شد.');
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('home');
    }

    private function startChallenge(Request $request, string $phone, string $purpose, ?string $name = null, ?string $invitation = null): void
    {
        [$challenge, $code] = $this->otp->send($phone, $purpose, $name, [
            'invitation' => $invitation,
        ]);

        $request->session()->put('otp_session', [
            'challenge_id' => $challenge->id,
            'phone' => $phone,
            'purpose' => $purpose,
            'invitation' => $invitation,
        ]);
        $request->session()->put('otp_exposed_code', $code);
        $request->session()->put('otp_last_page', $purpose === 'register' ? 'register' : 'login');
    }

    private function hitRateLimit(Request $request, string $phone): void
    {
        $key = 'otp-send:'.$phone.'|'.$request->ip();

        if (RateLimiter::tooManyAttempts($key, 6)) {
            throw ValidationException::withMessages([
                'phone' => 'تعداد درخواست‌ها زیاد است. کمی بعد دوباره تلاش کنید.',
            ]);
        }

        RateLimiter::hit($key, 60);
    }

    /** @return array{code: string, teamName: string}|null */
    private function teamInvitation(Request $request): ?array
    {
        return $this->teamInvitationFromCode($request->query('invitation'));
    }

    /** @return array{code: string, teamName: string}|null */
    private function teamInvitationFromCode(mixed $code): ?array
    {
        if (! is_string($code) || $code === '') {
            return null;
        }

        $invitation = TeamInvitation::query()
            ->with('team')
            ->where('code', $code)
            ->whereNull('accepted_at')
            ->where(fn ($query) => $query
                ->whereNull('expires_at')
                ->orWhere('expires_at', '>=', now()))
            ->first();

        if (! $invitation) {
            return null;
        }

        return [
            'code' => $invitation->code,
            'teamName' => $invitation->team->name,
        ];
    }
}
