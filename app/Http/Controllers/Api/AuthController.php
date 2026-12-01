<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;

use Illuminate\Http\Request;

use App\Models\User;
use App\Models\Client;

use Illuminate\Support\Str;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;


class AuthController extends BaseController
{
    // [CL-069] open API sign-up removed.

    public function login(Request $request)
    {
        if (Auth::attempt(['email' => $request->email, 'password' => $request->password, 'is_active' => true])) { // CL-130: inactive accounts get no machine login (back office already refused them)
            $user = Auth::user();
            $success['token'] =  $user->createToken('api')->plainTextToken;
            $success['name'] =  $user->name;

            return $this->sendResponse($success, 'User login successfully.');
        } else {
            return $this->sendError(
                'Unauthorised.', 
                ['error' => 'Unauthorised'],
                401,
                Config::get('app.status_codes')['unauthorised']
            );
        }
    }

    public function logout(Request $request)
    {
        auth()->user()->tokens()->delete();

        return $this->sendResponse([], 'User logout successfully.');
    }
}
