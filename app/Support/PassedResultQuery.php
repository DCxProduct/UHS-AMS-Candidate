<?php

namespace App\Support;

use App\Enums\WorkflowStageType;
use Illuminate\Database\Eloquent\Builder;

/** Shared result eligibility for dedicated storage and the two result pages. */
final class PassedResultQuery
{
    public static function apply(
        Builder $query,
        string $resultMenu = PassedResultMenuOptions::EXAM_RESULTS,
        ?string $hiddenFlag = null,
    ): Builder {
        $resultMenu = PassedResultMenuOptions::normalize($resultMenu);

        WorkflowPassedResultRouting::apply($query, $resultMenu)
            ->where(function (Builder $query): void {
                $query->where(fn (Builder $legacy): Builder => WorkflowProgressQuery::legacy($legacy)
                    ->where('data->candidate_status', 'passed'))
                    ->orWhere(function (Builder $ordered): void {
                        WorkflowProgressQuery::ordered($ordered)
                            ->where(function (Builder $eligible): void {
                                $eligible->where(function (Builder $current): void {
                                    $current->where('data->workflow_progress->current_type', WorkflowStageType::Completed->value)
                                        ->where('data->workflow_progress->submitted', true)
                                        ->where('data->workflow_progress->finished', false)
                                        ->where(fn (Builder $status): Builder => $status->whereNull('review_status')
                                            ->orWhereNotIn('review_status', ['draft', 'rejected', 'failed']))
                                        ->where(fn (Builder $status): Builder => $status->whereNull('data->registration_status')
                                            ->orWhereNotIn('data->registration_status', ['draft', 'rejected', 'failed']))
                                        ->where(fn (Builder $status): Builder => $status->whereNull('data->candidate_status')
                                            ->orWhereNotIn('data->candidate_status', ['draft', 'rejected', 'failed']));
                                })->orWhere(function (Builder $finished): void {
                                    $finished->where('data->candidate_status', 'passed')
                                        ->where(fn (Builder $progress): Builder => $progress
                                            ->where('data->workflow_progress->ready_for_final', true)
                                            ->orWhere('data->workflow_progress->finished', true));
                                });
                            });
                    });
            })
            ->whereHas('customForm', function (Builder $query): void {
                $query->where('is_active', true)
                    ->where('slug', '!=', 'profile');
            });

        if ($hiddenFlag) {
            MenuRecordVisibility::visible($query, $hiddenFlag);
        }

        return $query;
    }
}
