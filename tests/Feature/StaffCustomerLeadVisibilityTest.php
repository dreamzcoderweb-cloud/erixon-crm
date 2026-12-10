<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Followup;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class StaffCustomerLeadVisibilityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function ($table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('roles', function ($table) {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('model_has_roles', function ($table) {
            $table->unsignedBigInteger('role_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
        });

        Schema::create('branches', function ($table) {
            $table->id();
            $table->unsignedBigInteger('manager_id')->nullable();
            $table->softDeletes();
        });

        Schema::create('teams', function ($table) {
            $table->id();
            $table->unsignedBigInteger('leader_id')->nullable();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->softDeletes();
        });

        Schema::create('customers', function ($table) {
            $table->id('customer_id');
            $table->string('name');
            $table->string('mobile');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('owner_by')->nullable();
            $table->unsignedBigInteger('assign_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('leads', function ($table) {
            $table->id('lead_id');
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->string('lead_title');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->unsignedBigInteger('assigned_to')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('followups', function ($table) {
            $table->id('followups_id');
            $table->unsignedBigInteger('lead_id')->nullable();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->unsignedBigInteger('forward_to')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function test_sales_team_and_other_staff_have_their_configured_customer_and_lead_visibility(): void
    {
        $salesTeamRoleId = $this->createRole('Sales Team');
        $otherRoleId = $this->createRole('Other Role');

        $salesCreator = $this->createUser('sales-creator@example.test');
        $this->assignRole($salesCreator, $salesTeamRoleId);

        $otherCreator = $this->createUser('other-creator@example.test');
        $this->assignRole($otherCreator, $otherRoleId);

        $salesViewer = $this->createUser('sales-viewer@example.test');
        $this->assignRole($salesViewer, $salesTeamRoleId);

        $otherViewer = $this->createUser('other-viewer@example.test');
        $this->assignRole($otherViewer, $otherRoleId);

        $salesCustomerId = $this->createCustomer('Sales Team Customer', '9000000001', $salesCreator->id);
        $otherCustomerId = $this->createCustomer('Other Staff Customer', '9000000002', $otherCreator->id);
        $uncreatedCustomerId = $this->createCustomer('Unattributed Customer', '9000000003');

        $salesLeadId = $this->createLead($salesCustomerId, 'Sales Team Lead', $salesCreator->id);
        $otherLeadId = $this->createLead($otherCustomerId, 'Other Staff Lead', $otherCreator->id);
        $this->createLead($uncreatedCustomerId, 'Unattributed Lead');
        $salesFollowupId = $this->createFollowup($salesLeadId, $salesCustomerId, $salesCreator->id);
        $otherFollowupId = $this->createFollowup($otherLeadId, $otherCustomerId, $otherCreator->id);
        $assignedFollowupId = $this->createFollowup($otherLeadId, $otherCustomerId, $otherCreator->id, $salesViewer->id);
        $this->createFollowup(null, $uncreatedCustomerId);

        $this->assertEqualsCanonicalizing(
            [$salesCustomerId],
            Customer::forUser($salesViewer)->pluck('customer_id')->all()
        );
        $this->assertEqualsCanonicalizing(
            [$salesLeadId, $otherLeadId],
            Lead::forUser($salesViewer)->pluck('lead_id')->all()
        );
        $this->assertEqualsCanonicalizing(
            [$salesFollowupId, $assignedFollowupId],
            Followup::forUser($salesViewer)->pluck('followups_id')->all()
        );

        $this->assertEqualsCanonicalizing(
            [$salesCustomerId, $otherCustomerId],
            Customer::forUser($otherViewer)->pluck('customer_id')->all()
        );
        $this->assertEqualsCanonicalizing(
            [$salesLeadId, $otherLeadId],
            Lead::forUser($otherViewer)->pluck('lead_id')->all()
        );
        $this->assertEqualsCanonicalizing(
            [$salesFollowupId, $otherFollowupId, $assignedFollowupId],
            Followup::forUser($otherViewer)->pluck('followups_id')->all()
        );
    }

    private function createUser(string $email): User
    {
        $now = now();
        $id = DB::table('users')->insertGetId([
            'name' => $email,
            'email' => $email,
            'password' => 'password',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return User::findOrFail($id);
    }

    private function createRole(string $name): int
    {
        $now = now();

        return DB::table('roles')->insertGetId([
            'name' => $name,
            'guard_name' => 'web',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function assignRole(User $user, int $roleId): void
    {
        DB::table('model_has_roles')->insert([
            'role_id' => $roleId,
            'model_type' => User::class,
            'model_id' => $user->id,
        ]);
    }

    private function createCustomer(string $name, string $mobile, ?int $createdBy = null): int
    {
        $now = now();

        return DB::table('customers')->insertGetId([
            'name' => $name,
            'mobile' => $mobile,
            'created_by' => $createdBy,
            'created_at' => $now,
            'updated_at' => $now,
        ], 'customer_id');
    }

    private function createLead(int $customerId, string $title, ?int $createdBy = null): int
    {
        $now = now();

        return DB::table('leads')->insertGetId([
            'customer_id' => $customerId,
            'lead_title' => $title,
            'created_by' => $createdBy,
            'created_at' => $now,
            'updated_at' => $now,
        ], 'lead_id');
    }

    private function createFollowup(?int $leadId, int $customerId, ?int $createdBy = null, ?int $forwardTo = null): int
    {
        $now = now();

        return DB::table('followups')->insertGetId([
            'lead_id' => $leadId,
            'customer_id' => $customerId,
            'created_by' => $createdBy,
            'forward_to' => $forwardTo,
            'created_at' => $now,
            'updated_at' => $now,
        ], 'followups_id');
    }
}
