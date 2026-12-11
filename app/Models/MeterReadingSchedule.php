<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

class MeterReadingSchedule extends Model
{
    use HasFactory;

    /**
     * Columns on meter_reading_schedules (see 2026_06_13_184922_create_meter_reading_schedules_table).
     */
    protected $fillable = [
        'consumer_zone_id',
        'assigned_reader_id',
        'bill_month',
        'bill_date',
        'due_date',
        'disconnection_date',
        'previous_reading_date',
        'previous_reading',
        'current_reading',
        'reading_date',
        'consumption',
        'current_billing',
        'arrears',
        'penalty',
        'meter_rental_arrears',
        'prior_years',
        'total_amount',
        'status',
        'sedr_number',
        'prepared_by',
    ];

    protected $casts = [
        'bill_month' => 'date',
        'bill_date' => 'date',
        'due_date' => 'date',
        'disconnection_date' => 'date',
        'previous_reading_date' => 'date',
        'reading_date' => 'date',
        'current_billing' => 'decimal:2',
        'arrears' => 'decimal:2',
        'penalty' => 'decimal:2',
        'meter_rental_arrears' => 'decimal:2',
        'prior_years' => 'decimal:2',
        'total_amount' => 'decimal:2',
    ];

    protected $appends = [
        'account_number',
        'account_name',
        'address',
        'category',
        'meter_number',
        'zone',
    ];

    public function consumerZone()
    {
        return $this->belongsTo(ConsumerZone::class, 'consumer_zone_id');
    }

    /** @deprecated Use consumerZone() */
    public function consumer()
    {
        return $this->consumerZone();
    }

    public function assignedReader()
    {
        return $this->belongsTo(User::class, 'assigned_reader_id');
    }

    public function downloadedReading()
    {
        return $this->hasOne(DownloadedReading::class, 'schedule_id');
    }

    public function ledgerEntries()
    {
        return $this->hasMany(ConsumerLedger::class, 'schedule_id');
    }

    /**
     * Keep only attributes that exist on meter_reading_schedules.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function filterTableAttributes(array $data): array
    {
        if (!Schema::hasTable('meter_reading_schedules')) {
            return $data;
        }

        $payload = [];
        foreach ($data as $key => $value) {
            if (Schema::hasColumn('meter_reading_schedules', $key)) {
                $payload[$key] = $value;
            }
        }

        return $payload;
    }

    public function getAccountNumberAttribute(): ?string
    {
        return $this->relationLoaded('consumerZone')
            ? ($this->consumerZone->account_no ?? null)
            : ($this->consumerZone()->value('account_no'));
    }

    public function getAccountNameAttribute(): ?string
    {
        return $this->relationLoaded('consumerZone')
            ? ($this->consumerZone->account_name ?? null)
            : ($this->consumerZone()->value('account_name'));
    }

    public function getAddressAttribute(): ?string
    {
        return $this->relationLoaded('consumerZone')
            ? ($this->consumerZone->address ?? null)
            : ($this->consumerZone()->value('address'));
    }

    public function getCategoryAttribute(): ?string
    {
        return $this->relationLoaded('consumerZone')
            ? ($this->consumerZone->category_code ?? null)
            : ($this->consumerZone()->value('category_code'));
    }

    public function getMeterNumberAttribute(): ?string
    {
        return $this->relationLoaded('consumerZone')
            ? ($this->consumerZone->meter_number ?? null)
            : ($this->consumerZone()->value('meter_number'));
    }

    public function getZoneAttribute(): ?string
    {
        // Prefer selected/joined column when present (e.g. cz.zone_code as zone)
        if (array_key_exists('zone', $this->attributes) && $this->attributes['zone'] !== null && $this->attributes['zone'] !== '') {
            return (string) $this->attributes['zone'];
        }

        return $this->relationLoaded('consumerZone')
            ? ($this->consumerZone->zone_code ?? null)
            : ($this->consumerZone()->value('zone_code'));
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeForZoneCode(Builder $query, string $zone): Builder
    {
        return $query->whereHas('consumerZone', function (Builder $q) use ($zone) {
            ConsumerZone::applyZoneCodeConstraint($q, $zone, 'zone_code');
        });
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeJoinConsumerZone(Builder $query, string $alias = 'cz'): Builder
    {
        $table = $query->getModel()->getTable();

        if (!$this->queryHasJoin($query, $alias)) {
            $query->leftJoin("consumer_zone as {$alias}", "{$table}.consumer_zone_id", '=', "{$alias}.id");
        }

        return $query;
    }

    /**
     * MySQL/MariaDB: ORDER BY numeric segment after last "-" in account_no.
     */
    public static function accountTailNumericOrderExpression(string $accountColumn = 'cz.account_no'): string
    {
        return "CAST(SUBSTRING_INDEX(TRIM(COALESCE({$accountColumn}, '')), '-', -1) AS UNSIGNED)";
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeOrderByAccountNumberTail(Builder $query): Builder
    {
        $driver = $query->getConnection()->getDriverName();
        $table = $query->getModel()->getTable();

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $query->joinConsumerZone();

            return $query
                ->orderByRaw(static::accountTailNumericOrderExpression())
                ->orderBy('cz.account_no');
        }

        return $query->orderBy("{$table}.consumer_zone_id");
    }

    private function queryHasJoin(Builder $query, string $alias): bool
    {
        $joins = $query->getQuery()->joins ?? [];

        foreach ($joins as $join) {
            if (isset($join->table) && str_contains((string) $join->table, $alias)) {
                return true;
            }
        }

        return false;
    }
}
