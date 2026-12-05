<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Users\StoreUserRequest;
use App\Http\Requests\Users\UpdateUserRequest;
use App\Http\Resources\ManagedUserResource;
use App\Models\User;
use App\Services\Users\UserService;
use Database\Seeders\RolesAndPermissionsSeeder as Roles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rules\Password;
use Spatie\Permission\Models\Role;

/** إدارة المستخدمين: كلها بصلاحية users.manage، وفي فرع المدير فقط. */
class UserController extends Controller
{
    /** GET /api/v1/users */
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorizeManage($request);

        $users = User::query()
            ->where('branch_id', $request->user()->branch_id)
            ->with('roles')
            ->withCount('devices')
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->get();

        return ManagedUserResource::collection($users);
    }

    /** POST /api/v1/users */
    public function store(StoreUserRequest $request, UserService $service): JsonResponse
    {
        $user = $service->create($request->user(), $request->validated());

        return ManagedUserResource::make($user->load('roles')->loadCount('devices'))->response()->setStatusCode(201);
    }

    /** PATCH /api/v1/users/{user} */
    public function update(UpdateUserRequest $request, User $user, UserService $service): ManagedUserResource
    {
        $this->ensureSameBranch($request, $user);

        return ManagedUserResource::make($service->update($request->user(), $user, $request->validated())->load('roles')->loadCount('devices'));
    }

    /** PUT /api/v1/users/{user}/password  Body: { password, password_confirmation } */
    public function password(Request $request, User $user, UserService $service): JsonResponse
    {
        $this->authorizeManage($request);
        $this->ensureSameBranch($request, $user);
        $data = $request->validate(['password' => ['required', 'string', 'confirmed', Password::min(8)]], [], ['password' => 'كلمة المرور']);

        $service->resetPassword($request->user(), $user, $data['password']);

        return response()->json(['message' => 'تم تغيير كلمة المرور.']);
    }

    /** GET /api/v1/roles  الأدوار وصلاحيات كل دور بأسمائها العربية. */
    public function roles(Request $request): JsonResponse
    {
        $this->authorizeManage($request);

        $labels = ['admin' => 'مدير', 'cashier' => 'كاشير', 'inventory_manager' => 'مسؤول مخزون'];

        $roles = Role::query()->with('permissions')->whereIn('name', array_keys($labels))->get()
            ->sortBy(fn (Role $r) => array_search($r->name, array_keys($labels), true))
            ->values()
            ->map(fn (Role $r) => [
                'name' => $r->name,
                'label' => $labels[$r->name],
                'permissions' => $r->permissions->pluck('name')
                    ->map(fn (string $p) => ['name' => $p, 'label' => Roles::PERMISSIONS[$p] ?? $p])
                    ->values(),
            ]);

        return response()->json(['data' => $roles]);
    }

    private function authorizeManage(Request $request): void
    {
        abort_unless($request->user()->can('users.manage'), 403);
    }

    private function ensureSameBranch(Request $request, User $user): void
    {
        abort_if($user->branch_id !== $request->user()->branch_id, 404);
    }
}
