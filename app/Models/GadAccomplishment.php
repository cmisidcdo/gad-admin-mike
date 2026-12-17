<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class GadAccomplishment extends Model
{
    use SoftDeletes;

    public const STATUSES = [
        'Encoding process',
        'Submitted to GAD Office',
        'Submitted to CPDO',
        'Returned to Office',
        'Rejected',
        'Endorsed to DILG',
    ];

    protected $fillable = [
        'year', 'total_office_budget', 'status', 'status_remarks', 'status_date',
        'ar_attachment', 'reviewer_attachment', 'attached_to_gpb_id', 'created_by',
        'department_id',
    ];

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function department()
    {
        return $this->belongsTo(TblRefDepartment::class, 'department_id', 'department_id');
    }

    protected $casts = [
        'status_date' => 'date',
        'total_office_budget' => 'decimal:2',
    ];

    public function entries()
    {
        return $this->hasMany(GadAccomplishmentEntry::class);
    }

    public function attributedPrograms()
    {
        return $this->hasMany(GadAccomplishmentAttributedProgram::class);
    }

    public function statusLogs()
    {
        return $this->hasMany(GadAccomplishmentStatusLog::class)->latest();
    }

    public function gpbPlan()
    {
        return $this->belongsTo(GadPlan::class, 'attached_to_gpb_id');
    }

    /**
     * Reflect (copy) Org/Client-focused entries and Attributed Programs
     * from the attached GPB Plan without duplicating existing rows.
     */
    public function syncFromGpbPlan(): int
    {
        if (!$this->attached_to_gpb_id) {
            return 0;
        }

        $plan = GadPlan::with(['entries', 'attributedPrograms'])->find($this->attached_to_gpb_id);
        if (!$plan) {
            return 0;
        }

        $added = 0;

        foreach ($plan->entries as $pe) {
            $issueText = trim((string) $pe->gender_issue);
            if ($issueText === '') {
                $issueText = trim((string) $pe->title_description);
            }

            $exists = $this->entries()
                ->where('gad_objective', $pe->gad_objective)
                ->where('lgu_program', $pe->lgu_program)
                ->where('gad_activity', $pe->gad_activity)
                ->where('performance_indicator', $pe->performance_indicator)
                ->exists();

            if (!$exists) {
                $this->entries()->create([
                    'focus' => $pe->focused,
                    'gender_issue' => $issueText,
                    'gad_objective' => $pe->gad_objective,
                    'lgu_program' => $pe->lgu_program,
                    'gad_activity' => $pe->gad_activity,
                    'performance_indicator' => $pe->performance_indicator,
                    'actual_results' => null,
                    'approved_gad_budget' => (float) $pe->moe + (float) $pe->ps + (float) $pe->co,
                    'actual_cost' => 0,
                    'variance_remarks' => null,
                ]);
                $added++;
            }
        }

        foreach ($plan->attributedPrograms as $pa) {
            $exists = $this->attributedPrograms()
                ->where('title', $pa->title)
                ->exists();

            if (!$exists) {
                $this->attributedPrograms()->create([
                    'title' => $pa->title,
                    'checklist_score_desc' => $pa->checklist,
                    'hgdg_score' => (float) $pa->hgdg_score,
                    'total_annual_cost' => (float) $pa->total_annual_budget,
                    'gad_attributed_cost' => (float) $pa->gad_attributed_budget,
                    'variance_remarks' => null,
                ]);
                $added++;
            }
        }

        return $added;
    }

    /**
     * Total GAD Expenditure = sum of actual_cost from entries + sum of gad_attributed_cost
     */
    public function getTotalGadExpenditureAttribute(): float
    {
        $entries = (float) $this->entries()->sum('actual_cost');
        $attributed = (float) $this->attributedPrograms()->sum('gad_attributed_cost');

        return $entries + $attributed;
    }

    public function getGadPercentageAttribute(): float
    {
        return $this->total_office_budget > 0
            ? ($this->total_gad_expenditure / (float) $this->total_office_budget) * 100
            : 0;
    }
}

