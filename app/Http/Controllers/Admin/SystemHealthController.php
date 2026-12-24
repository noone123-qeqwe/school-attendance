<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Auth;

class SystemHealthController extends Controller
{
    public function index()
    {
        abort_if(!Auth::user()?->canMutateAsAdmin(), 403);
        return redirect()->route('admin.system-update.index', ['tab' => 'health']);
    }
}
