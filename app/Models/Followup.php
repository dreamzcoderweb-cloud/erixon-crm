<?php

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Followup extends Model
{
    use HasFactory, SoftDeletes, Auditable;

    protected $table = 'followups';
    protected $primaryKey = 'followups_id';

    protected $fillable = [
        'customer_id',
        'lead_id',
        'followup_type',
        'duration',
        'remarks',
        'next_followup_date',
        'followup_status',
        'forward_to',
        'created_by',
        'custom_fields',
    ];

    protected $casts = [
        'custom_fields' => 'array',
    ];

    public function customer()
    {
        return $this->belongsTo(Customer::class, 'customer_id', 'customer_id');
    }

    public function lead()
    {
        return $this->belongsTo(Lead::class, 'lead_id', 'lead_id');
    }

    public function forwardToUser()
    {
        return $this->belongsTo(User::class, 'forward_to', 'id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by', 'id');
    }

    public function reassignments()
    {
        return $this->hasMany(FollowupReassignment::class, 'followup_id', 'followups_id');
    }

    /**
     * Scope follow-ups accessible by a specific user (role hierarchy: Admin -> Branch Manager -> Team Leader -> Staff).
     */
    public function scopeForUser($query, $user)
    {
        if (!$user) {
            return $query->whereRaw('1 = 0');
        }

        if ($user->isAdmin() || $user->isSuperAdmin()) {
            return $query;
        }

        $userId = $user->id;

        return $query->where(function ($visibilityQuery) use ($user, $userId) {
            if ($user->isSalesTeam()) {
                $visibilityQuery->whereHas('creator.roles', function ($roleQuery) {
                    $roleQuery->whereRaw('LOWER(roles.name) = ?', ['sales team']);
                });
            } else {
                $visibilityQuery->whereNotNull('followups.created_by');
            }

            $visibilityQuery->orWhere(function ($existingScope) use ($user, $userId) {
                // Branch Manager scope: own follow-ups + follow-ups linked to their branch(es)
                if ($user->isBranchManager()) {
                    $branchIds = $user->accessibleBranchIds();
                    if (!empty($branchIds)) {
                        $existingScope->where(function ($q) use ($branchIds, $userId) {
                            $q->where('forward_to', $userId)
                                ->orWhere('created_by', $userId)
                                ->orWhereHas('creator', function ($uq) use ($branchIds) {
                                    $uq->whereIn('users.branch_id', $branchIds)
                                        ->orWhereHas('branches', fn($bq) => $bq->whereIn('branches.id', $branchIds));
                                })
                                ->orWhereHas('lead', function ($lq) use ($branchIds) {
                                    $lq->whereIn('leads.branch_id', $branchIds)
                                        ->orWhereHas('branches', fn($bq) => $bq->whereIn('branches.id', $branchIds));
                                })
                                ->orWhereHas('customer', function ($cq) use ($branchIds) {
                                    $cq->whereIn('customers.branch_id', $branchIds)
                                        ->orWhereHas('branches', fn($bq) => $bq->whereIn('branches.id', $branchIds));
                                });
                        });

                        return;
                    }
                }

                // Team Leader scope: own follow-ups + follow-ups linked to their team(s)
                if ($user->isTeamLeader()) {
                    $teamIds = $user->accessibleTeamIds();
                    if (!empty($teamIds)) {
                        $existingScope->where(function ($q) use ($teamIds, $userId) {
                            $q->where('forward_to', $userId)
                                ->orWhere('created_by', $userId)
                                ->orWhereHas('creator', function ($uq) use ($teamIds) {
                                    $uq->whereIn('users.team_id', $teamIds)
                                        ->orWhereHas('teams', fn($tq) => $tq->whereIn('teams.id', $teamIds));
                                })
                                ->orWhereHas('lead', function ($lq) use ($teamIds) {
                                    $lq->whereIn('leads.team_id', $teamIds)
                                        ->orWhereHas('teams', fn($tq) => $tq->whereIn('teams.id', $teamIds));
                                })
                                ->orWhereHas('customer', function ($cq) use ($teamIds) {
                                    $cq->whereIn('customers.team_id', $teamIds)
                                        ->orWhereHas('teams', fn($tq) => $tq->whereIn('teams.id', $teamIds));
                                });
                        });

                        return;
                    }
                }

                // Staff scope: own follow-ups (forwarded, created, or linked to own leads/customers)
                $existingScope->where(function ($q) use ($userId) {
                    $q->where('forward_to', $userId)
                        ->orWhere(function ($q2) use ($userId) {
                            $q2->whereNull('forward_to')
                                ->where('created_by', $userId);
                        })
                        ->orWhere('created_by', $userId)
                        ->orWhereHas('lead', function ($lq) use ($userId) {
                            $lq->where('assigned_to', $userId)
                                ->orWhere('created_by', $userId);
                        })
                        ->orWhereHas('customer', function ($cq) use ($userId) {
                            $cq->where('created_by', $userId)
                                ->orWhere('owner_by', $userId)
                                ->orWhere('assign_by', $userId);
                        });
                });
            });
        });
    }

    protected static function booted(): void
    {
        static::created(function (Followup $fu) {
            try { \App\Services\SmsService::sendForFollowupCreated($fu); } catch (\Throwable $e) {}
        });
    }
}
