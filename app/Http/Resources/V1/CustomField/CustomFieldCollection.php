<?php

declare(strict_types=1);

namespace App\Http\Resources\V1\CustomField;

use Illuminate\Http\Resources\Json\ResourceCollection;

class CustomFieldCollection extends ResourceCollection
{
    /**
     * The resource that this resource collects.
     *
     * @var string
     */
    public $collects = CustomFieldResource::class;
}
