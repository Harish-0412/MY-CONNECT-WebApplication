<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new LogicException('The Phase 0 fixture is available in local and testing environments.');
        }

        $fixture = json_decode(file_get_contents(base_path('../fixtures/phase0.json')), true, flags: JSON_THROW_ON_ERROR);

        DB::transaction(function () use ($fixture): void {
            $organization = $fixture['organization'];
            DB::table('organizations')->upsert([$organization], ['id']);
            foreach ($fixture['branches'] as $branch) {
                DB::table('branches')->upsert([$branch + ['organization_id' => $organization['id']]], ['id']);
            }
            DB::table('teams')->upsert($fixture['teams'], ['id']);

            foreach ($fixture['employees'] as $employee) {
                $user = User::firstOrCreate(
                    ['email' => $employee['id'].'@example.test'],
                    ['name' => $employee['name'], 'password' => Str::random(64)],
                );
                $user->update(['name' => $employee['name']]);
                DB::table('employees')->upsert([Arr::except($employee, 'name') + [
                    'user_id' => $user->id,
                    'organization_id' => $organization['id'],
                ]], ['id']);
            }

            DB::table('fixture_customers')->upsert($fixture['customers'], ['id']);
        });
    }
}
