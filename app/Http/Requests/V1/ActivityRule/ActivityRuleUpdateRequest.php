<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\ActivityRule;

/**
 * Replaces all fields of the rule; fields that are left out get their default value
 */
class ActivityRuleUpdateRequest extends ActivityRuleStoreRequest {}
