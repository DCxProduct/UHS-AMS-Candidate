<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;

/** Keep entrance statistics eligibility identical for applications and dedicated rows. */
final class EntranceStatisticsQuery
{
    public static function apply(Builder $query): Builder
    {
        return StatisticsPaymentEligibility::apply($query)
            ->tap(fn (Builder $query): Builder => WorkflowStatisticsRouting::apply($query, StatisticsMenuOptions::ENTRANCE_EXAM_STATISTICS))
            ->with([
                'creator',
                'customForm',
            ])
            ->whereHas('customForm', function (Builder $query): void {
                $query->where('is_active', true)
                    ->where('slug', '!=', 'profile');
            })
            ->where(function (Builder $query): void {
                $query->where(fn (Builder $ordered): Builder => WorkflowProgressQuery::ordered($ordered))
                    ->orWhere(function (Builder $legacy): void {
                        WorkflowProgressQuery::legacy($legacy)
                            ->whereIn('review_status', ['accepted', 'approved', 'passed']);
                    });
            })
            ->where(function (Builder $query): void {
                $query
                    ->whereNull('data->candidate_status')
                    ->orWhere('data->candidate_status', '')
                    ->orWhere('data->candidate_status', 'pending')
                    ->orWhere('data->candidate_status', 'passed');
            })
            ->tap(fn (Builder $query): Builder => MenuRecordVisibility::visible($query, 'hidden_from_review_applications'))
            ->latest('id');
    }
}
