<?php

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Proposal extends Model
{
    use HasFactory, SoftDeletes, Auditable;

    protected $table = 'proposals';
    protected $primaryKey = 'proposal_id';
    protected $auditModule = 'Proposal';

    protected $fillable = [
        'proposal_number',
        'customer_id',
        'customer_name',
        'customer_type',
        'customer_mobile',
        'customer_email',
        'email',
        'lead_requirement_id',
        'lead_requirement_name',
        'sales_manager_id',
        'sales_manager_name',
        'sales_manager_mobile',
        'notes',
        'custom_fields',
        'subtotal',
        'total_tax',
        'total_amount',
        'status',
        'created_by',
    ];

    public function setEmailAttribute($value)
    {
        $this->attributes['customer_email'] = $value;
    }

    public function getEmailAttribute()
    {
        return $this->attributes['customer_email'] ?? null;
    }

    protected $casts = [
        'custom_fields' => 'array',
        'subtotal'     => 'decimal:2',
        'total_tax'    => 'decimal:2',
        'total_amount' => 'decimal:2',
        'created_at'   => 'datetime',
        'updated_at'   => 'datetime',
    ];

    protected static function booted()
    {
        static::deleting(function ($proposal) {
            if ($proposal->isForceDeleting()) {
                $proposal->items()->forceDelete();
            } else {
                $proposal->items()->delete();
            }
        });

        static::restoring(function ($proposal) {
            $proposal->items()->restore();
        });

        static::created(function (Proposal $proposal) {
            try { \App\Services\SmsService::sendForProposalCreated($proposal); } catch (\Throwable $e) {}
        });
    }

    public function items()
    {
        return $this->hasMany(ProposalItem::class, 'proposal_id', 'proposal_id');
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class, 'customer_id', 'customer_id');
    }

    public function leadRequirement()
    {
        return $this->belongsTo(LeadRequirement::class, 'lead_requirement_id', 'lead_requirements_id');
    }

    public function salesManager()
    {
        return $this->belongsTo(User::class, 'sales_manager_id', 'id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by', 'id');
    }

    /**
     * Scope for User-based data isolation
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

        return $query->where(function ($q) use ($userId) {
            $q->where('sales_manager_id', $userId)
              ->orWhere('created_by', $userId);
        });
    }

    /**
     * Normalize proposal items and compute subtotal, total_tax, and total_amount in a single pass.
     * Supports unit quantity slabs (`package` qty + optional `product_package` label)
     * as well as fixed/custom services (`product_package` name + default `package` qty = 1).
     */
    public static function prepareItemsAndTotals(array $rawItems): array
    {
        $subtotal = 0;
        $totalTax = 0;
        $totalAmount = 0;
        $normalized = [];

        foreach ($rawItems as $item) {
            $pkgLabelRaw = isset($item['product_package']) ? trim((string) $item['product_package']) : '';
            $qtyRaw = $item['package'] ?? null;

            if ($qtyRaw !== null && $qtyRaw !== '') {
                $packageQty = (float) str_replace(',', '', (string) $qtyRaw);
            } elseif ($pkgLabelRaw !== '' && is_numeric(str_replace(',', '', $pkgLabelRaw))) {
                $packageQty = (float) str_replace(',', '', $pkgLabelRaw);
            } else {
                $packageQty = 1.0;
            }

            $productPackage = $pkgLabelRaw !== '' ? $pkgLabelRaw : (string) $packageQty;

            $paisa = (float) ($item['price'] ?? 0);
            $itemSubtotal = round($packageQty * $paisa, 2);

            $taxPct = (float) ($item['tax_percentage'] ?? 0);
            $taxAmt = isset($item['tax_amount']) && $item['tax_amount'] !== '' && $item['tax_amount'] !== null
                ? (float) $item['tax_amount']
                : round(($itemSubtotal * $taxPct) / 100, 2);
            $lineAmt = isset($item['amount']) && $item['amount'] !== '' && $item['amount'] !== null
                ? (float) $item['amount']
                : round($itemSubtotal + $taxAmt, 2);

            $subtotal += $itemSubtotal;
            $totalTax += $taxAmt;
            $totalAmount += $lineAmt;

            $normalized[] = [
                'package'         => $packageQty,
                'product_package' => $productPackage,
                'price'           => $paisa,
                'subtotal'        => $itemSubtotal,
                'tax_percentage'  => $taxPct,
                'tax_amount'      => $taxAmt,
                'amount'          => $lineAmt,
            ];
        }

        return [
            'subtotal'     => round($subtotal, 2),
            'total_tax'    => round($totalTax, 2),
            'total_amount' => round($totalAmount, 2),
            'items'        => $normalized,
        ];
    }
}
