<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AttendanceParticipantLookup;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

final class VerifyAttendanceParticipantController extends Controller
{
    public function __invoke(Request $request, AttendanceParticipantLookup $lookup): JsonResponse
    {
        $email = $request->input('email');
        $email = is_string($email) ? mb_strtolower(trim($email)) : $email;
        if (Validator::make(['email' => $email], ['email' => ['required', 'string', 'email:rfc', 'max:255']])->fails()) {
            return response()->json([
                'error' => ['code' => 'INVALID_EMAIL', 'message' => 'A valid email address is required.'],
            ], 422)->header('Cache-Control', 'no-store');
        }

        try {
            $participant = $lookup->byEmail($email);
        } catch (HttpResponseException $exception) {
            return $exception->getResponse();
        }

        return response()->json(['participant' => $participant])->header('Cache-Control', 'no-store');
    }
}
