<?php

namespace App\Services;

use App\Models\Activity;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Defines every « à traiter » list once, so that a list and its counter can never disagree.
 */
class FollowUpService
{
    /**
     * @param  Builder<Activity>  $query
     * @return Builder<Activity>
     */
    public function openTasks(Builder $query): Builder
    {
        return $query->open()->has('company');
    }

    /**
     * @param  Builder<Activity>  $query
     * @return Builder<Activity>
     */
    public function tasksOf(Builder $query, User $user): Builder
    {
        return $this->openTasks($query)->where('owner_id', $user->getKey());
    }

    /**
     * @param  Builder<Activity>  $query
     * @return Builder<Activity>
     */
    public function lateTasks(Builder $query): Builder
    {
        return $this->openTasks($query)->late();
    }

    /**
     * @param  Builder<Activity>  $query
     * @return Builder<Activity>
     */
    public function doneActivities(Builder $query): Builder
    {
        return $query->whereNotNull('done_on')->has('company');
    }
}
