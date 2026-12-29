<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Installation extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_SCHEDULED = 'scheduled';

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELED = 'canceled';

    protected $fillable = [
        'equipment_id',
        'customer_id',
        'customer_quickbooks_id',
        'inst_manager_user_id',
        'worker_user_id',
        'status',
        'performed_at',
        'work_order_id',
    ];

    protected $casts = [
        'performed_at' => 'datetime',
    ];

    public function workOrder()
    {
        return $this->belongsTo(WorkOrder::class);
    }

    public function invoice()
    {
        return $this->hasOneThrough(Invoice::class, WorkOrder::class, 'id', 'work_order_id', 'work_order_id', 'id');
    }

    public function equipment(): BelongsTo
    {
        return $this->belongsTo(Equipment::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function instManager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'inst_manager_user_id');
    }

    public const WORKER_ROLES = ['Worker', 'Manager', 'Inst_Manager'];

    public function workers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'installation_worker');
    }

    public function hasWorker(User $user, bool $lock = false): bool
    {
        $query = $this->workers()->whereKey($user->id)->installationWorkers();

        return (bool) ($lock ? $query->lockForUpdate()->first() : $query->exists());
    }

    /** Legacy primary contact only. */
    public function worker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'worker_user_id');
    }

    public function steps(): HasMany
    {
        return $this->hasMany(InstallationStep::class)->orderBy('sort_order');
    }

    public function installedProducts(): HasMany
    {
        return $this->hasMany(InstalledProduct::class);
    }

    public function installedProductHistory(): Builder
    {
        return InstalledProduct::query()->where(function (Builder $query) {
            $query->where('installation_id', $this->id);
            if (\Illuminate\Support\Facades\Schema::hasColumn('installed_products', 'origin_installation_id')) {
                $query->orWhere('origin_installation_id', $this->id);
            }
        });
    }

    public function assignment(): HasOne
    {
        return $this->hasOne(InstallationAssignment::class);
    }
}
