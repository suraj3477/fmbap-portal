<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $defaultPassword = Hash::make('password@123');

        $users = [
            [
                'name'        => 'Super Admin',
                'email'       => 'admin@brahmaputraboard.gov.in',
                'role'        => 'super_admin',
                'state'       => null,
                'password'    => $defaultPassword,
                'is_approved' => true,
            ],
            [
                'name'        => 'Assam Water Resources',
                'email'       => 'assam@gov.in',
                'role'        => 'state_official',
                'state'       => 'Assam',
                'password'    => $defaultPassword,
                'is_approved' => true,
            ],
            [
                'name'        => 'Brahmaputra Board',
                'email'       => 'brahmaputraboard@gov.in',
                'role'        => 'board_official',
                'state'       => null,
                'password'    => $defaultPassword,
                'is_approved' => true,
            ],
            [
                'name'        => 'Ministry of Jal Shakti',
                'email'       => 'mojs@gov.in',
                'role'        => 'mojs_official',
                'state'       => null,
                'password'    => $defaultPassword,
                'is_approved' => true,
            ],
            [
                'name'        => 'Meghalaya Water Resources',
                'email'       => 'meghalaya@gmail.com',
                'role'        => 'state_official',
                'state'       => 'Meghalaya',
                'password'    => $defaultPassword,
                'is_approved' => true,
            ],
            [
                'name'        => 'Arunachal Pradesh WRD',
                'email'       => 'arunachal@gov.in',
                'role'        => 'state_official',
                'state'       => 'Arunachal Pradesh',
                'password'    => $defaultPassword,
                'is_approved' => true,
            ],
            [
                'name'        => 'Manipur Water Resources',
                'email'       => 'manipur@gov.in',
                'role'        => 'state_official',
                'state'       => 'Manipur',
                'password'    => $defaultPassword,
                'is_approved' => true,
            ],
            [
                'name'        => 'Mizoram PWD / IWRD',
                'email'       => 'mizoram@gov.in',
                'role'        => 'state_official',
                'state'       => 'Mizoram',
                'password'    => $defaultPassword,
                'is_approved' => true,
            ],
            [
                'name'        => 'Nagaland Water Resources',
                'email'       => 'nagaland@gov.in',
                'role'        => 'state_official',
                'state'       => 'Nagaland',
                'password'    => $defaultPassword,
                'is_approved' => true,
            ],
            [
                'name'        => 'Sikkim Water Resources',
                'email'       => 'sikkim@gov.in',
                'role'        => 'state_official',
                'state'       => 'Sikkim',
                'password'    => $defaultPassword,
                'is_approved' => true,
            ],
            [
                'name'        => 'Tripura PWD (WR)',
                'email'       => 'tripura@gov.in',
                'role'        => 'state_official',
                'state'       => 'Tripura',
                'password'    => $defaultPassword,
                'is_approved' => true,
            ],
            [
                'name'        => 'West Bengal Irrigation & Waterways',
                'email'       => 'westbengal@gov.in',
                'role'        => 'state_official',
                'state'       => 'West Bengal',
                'password'    => $defaultPassword,
                'is_approved' => true,
            ],
        ];

        foreach ($users as $u) {
            User::updateOrCreate(['email' => $u['email']], $u);
        }

        $this->call([
            BbReportingOfficerSeeder::class,
        ]);
    }
}