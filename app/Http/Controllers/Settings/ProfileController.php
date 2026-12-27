<?php

namespace App\Http\Controllers\Settings;

use App\Auth\EmailCode;
use App\Concerns\ProfileValidationRules;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\ProfileDeleteRequest;
use App\Http\Requests\Settings\ProfileUpdateRequest;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    use ProfileValidationRules;

    /**
     * Show the user's profile settings page.
     */
    public function edit(Request $request): Response
    {
        return Inertia::render('settings/Profile', [
            'mustVerifyEmail' => $request->user() instanceof MustVerifyEmail,
            'status' => $request->session()->get('status'),
            'hasPassword' => $request->user()?->password !== null,
            'emailCode' => (new EmailCode(EmailCode::CHANGE_EMAIL))->pending(),
            'reachesInbox' => EmailCode::reachesInbox(),
        ]);
    }

    /**
     * Update the user's profile information. A new email address is only taken once a code sent to it is typed in:
     * codes to that address are how the owner signs in, so a typo there would lock them out.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $user = $request->user();
        $user->update(['name' => $request->validated('name')]);
        $email = (string) $request->validated('email');
        if ($email === $user->email) {
            Inertia::flash('toast', ['type' => 'success', 'message' => __('Profile updated.')]);

            return to_route('profile.edit');
        }

        // Whoever holds the session could prove an address of their own: first check that it is still the owner.
        $confirmedAt = (int) $request->session()->get('auth.password_confirmed_at', 0);
        if (time() - $confirmedAt > (int) config('auth.password_timeout', 10800)) {
            return redirect()->guest(route('password.confirm'));
        }
        (new EmailCode(EmailCode::CHANGE_EMAIL))->send($email);

        return to_route('profile.edit');
    }

    /** Another code for the address waiting to be confirmed. */
    public function sendEmailCode(Request $request): RedirectResponse
    {
        $pending = (new EmailCode(EmailCode::CHANGE_EMAIL))->pending()
            ?? throw ValidationException::withMessages([
                'email' => 'That code has expired. Save the new address again.',
            ]);
        (new EmailCode(EmailCode::CHANGE_EMAIL))->send($pending['email']);

        return to_route('profile.edit');
    }

    /** The code proves the new address: it becomes the one to sign in with, verified. */
    public function confirmEmail(Request $request): RedirectResponse
    {
        $request->validate(['code' => ['required', 'string', 'max:20']]);
        $email = (new EmailCode(EmailCode::CHANGE_EMAIL))->check($request->string('code')->toString());
        $request->merge(['email' => $email])->validate(['email' => $this->emailRules($request->user()->id)]);

        $request->user()->forceFill(['email' => $email, 'email_verified_at' => now()])->save();
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Email address changed.']);

        return to_route('profile.edit');
    }

    /**
     * Delete the user's profile.
     */
    public function destroy(ProfileDeleteRequest $request): RedirectResponse
    {
        $user = $request->user();

        Auth::logout();

        $user->delete();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    }
}
