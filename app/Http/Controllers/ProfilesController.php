<?php

namespace App\Http\Controllers;

use App\Models\Profile;
use Illuminate\Http\Request;

class ProfilesController
{
    public function __invoke(Request $request)
    {
        $q = trim((string) $request->query('q', ''));

        $profiles = $q !== ''
            ? Profile::search($q)->take(200)->get()->load('account') // Laravel Scout (bounded)
            : Profile::with('account')->orderBy('username')->limit(200)->get();

        return view('profiles', ['profiles' => $profiles, 'q' => $q]);
    }
}
