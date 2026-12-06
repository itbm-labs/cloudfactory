<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Validation\PhpIni;
use Illuminate\Http\JsonResponse;

/**
 * The php.ini settings that a website can change, with the type and the range of each value
 * (the table phpIni of schema/input-rules.json). The web panel shows them next to the editor.
 */
class PhpIniController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => PhpIni::settings()]);
    }
}
