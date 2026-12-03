<?php

namespace App\Http\Controllers\Master;

use App\Enums\StaffRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\StaffRequest;
use App\Http\Resources\StaffResource;
use App\Models\Showroom;
use App\Models\User;
use App\Services\StaffAuthentication;
use App\Services\StaffManagement;
use Illuminate\Http\Request;
use Illuminate\View\View;

class StaffController extends Controller
{
    public function index(Request $request)
    {
        $users = User::with('showroom')->orderBy('name')->orderBy('id')->paginate(20);

        return $request->routeIs('api.*')
            ? StaffResource::collection($users)
            : view('master.users.index', compact('users'));
    }

    public function show(User $user): StaffResource
    {
        return new StaffResource($user);
    }

    public function create(): View
    {
        return $this->edit(new User(['active' => true]));
    }

    public function edit(User $user): View
    {
        return view('master.users.form', [
            'user' => $user,
            'showrooms' => Showroom::orderBy('name')->get(['id', 'name', 'active']),
            'roles' => StaffRole::assignable(),
            'localPasswords' => StaffAuthentication::localPasswordsEnabled(),
        ]);
    }

    public function store(StaffRequest $request, StaffManagement $staff)
    {
        $user = $staff->save(new User, $request->validated(), $request->user());

        return $request->routeIs('api.*')
            ? (new StaffResource($user))->response()->setStatusCode(201)
            : redirect()->route('admin.users.index')->with('success', 'Staff user created.');
    }

    public function update(StaffRequest $request, User $user, StaffManagement $staff)
    {
        $user = $staff->save($user, $request->validated(), $request->user());

        if ($request->routeIs('api.*')) {
            return new StaffResource($user);
        }

        if ($request->user()->is($user) && $user->wasChanged(User::SESSION_FIELDS)) {
            StaffAuthentication::endWebSession($request);

            return redirect()->route('login')->with('success', 'Staff user updated. Sign in again.');
        }

        return redirect()->route('admin.users.index')->with('success', 'Staff user updated.');
    }
}
