<?php

namespace App\Services;

use App\Models\AuditEvent;
use App\Models\ShopMembership;
use App\Models\User;

class Audit
{
    public static function record(string $action, ?int $shopId = null, ?int $actorId = null, ?string $subjectType = null, ?int $subjectId = null, ?string $targetOperatorName = null): void
    {
        $actorName = null;
        if ($actorId !== null) {
            $membership = $shopId !== null
                ? ShopMembership::where('shop_id', $shopId)->where('user_id', $actorId)->with('user')->first()
                : null;
            $actorName = $membership?->operatorName() ?? User::whereKey($actorId)->value('name');
        }
        AuditEvent::create(['action' => $action, 'shop_id' => $shopId, 'actor_id' => $actorId, 'actor_name' => $actorName,
            'target_operator_name' => $targetOperatorName, 'subject_type' => $subjectType, 'subject_id' => $subjectId,
            'request_id' => app()->runningInConsole() ? null : request()->attributes->get('request_id')]);
    }
}
