<?php

namespace App\Services;

use App\Models\AwbSequence;
use App\Models\Company;
use App\Models\Shipment;
use Illuminate\Support\Facades\DB;

class AwbGeneratorService
{
    /**
     * Generate the next unique AWB number for a company.
     */
    public function generate(int $companyId, string $prefix = 'TL'): string
    {
        return DB::transaction(function () use ($companyId, $prefix) {
            Company::lockForUpdate()->findOrFail($companyId);
            $seq = AwbSequence::where('company_id', $companyId)->lockForUpdate()->first();

            if (! $seq) {
                $seq = AwbSequence::create([
                    'company_id' => $companyId,
                    'prefix' => $companyId === 1 ? $prefix : $prefix.$companyId.'-',
                    'next_number' => 100001,
                ]);
            }

            $number = $seq->next_number;
            do {
                $awb = $seq->prefix.$number.$seq->suffix;
                $number++;
            } while (Shipment::withoutGlobalScope('workspace_access')->withTrashed()->where('awb_number', $awb)->exists());

            $seq->next_number = $number;
            $seq->save();

            return $awb;
        }, 5);
    }
}
