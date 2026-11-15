<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Enums\OrganizationStatus;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\RegisterRequest;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\User;
use App\Services\Auth\AuthPayload;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class RegisterController extends Controller
{
    public const TRIAL_DAYS = 14;

    public function __construct(private readonly AuthPayload $payload) {}

    /** Creates user + organization (trial, plan starter) + owner membership. No venue is created. */
    public function __invoke(RegisterRequest $request): JsonResponse
    {
        $user = DB::transaction(function () use ($request): User {
            $user = User::create([
                'name' => $request->string('name')->toString(),
                'email' => mb_strtolower($request->string('email')->toString()),
                'password' => $request->string('password')->toString(),
                'locale' => app()->getLocale(),
            ]);

            $organization = Organization::create([
                'name' => $request->string('organization_name')->toString(),
                'slug' => $this->uniqueSlug($request->string('organization_name')->toString()),
                'status' => OrganizationStatus::Trial,
                'plan_id' => Plan::where('code', 'starter')->value('id'),
                'trial_ends_at' => now()->addDays(self::TRIAL_DAYS),
                'settings' => array_filter([
                    'country' => $request->input('country', 'KZ'),
                    'timezone' => $request->input('timezone', 'Asia/Almaty'),
                ]),
            ]);

            Tenant::runAs($organization->id, fn () => Membership::create([
                'user_id' => $user->id,
                'role' => Role::Owner,
            ]));

            return $user;
        });

        return response()->json(
            ['data' => $this->payload->withToken($user, $request->string('device_name', 'web')->toString())],
            201,
        );
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'org';
        $slug = $base;
        while (Organization::withTrashed()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.Str::lower(Str::random(5));
        }

        return Str::limit($slug, 80, '');
    }
}
