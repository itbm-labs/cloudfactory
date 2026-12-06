<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\InterfacePreferences;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The theme and the language of the web panel that the user chooses (docs/interface.md). */
class InterfacePreferenceController extends Controller
{
    /**
     * Changes the theme or the language of the user. A field that the request does not have
     * stays the same. A null value removes the choice: the user then gets the default of the
     * brand. Only a sign-in session can change them, because they are settings of the web panel.
     */
    public function update(Request $request): JsonResponse
    {
        abort_unless(AuthController::isSession($request), 403, 'Only a sign-in session of the user can change the theme and the language.');
        $data = $request->validate(InterfacePreferences::rules());
        $user = $request->user();
        $user->forceFill($data)->save();

        return response()->json(InterfacePreferences::of($user));
    }
}
