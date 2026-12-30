<?php

namespace DreamFactory\Core\System\Models;

use Illuminate\Database\Eloquent\Model;

/** Whether the page of a key link shows rows of an API that charges for them, and who said so last (see ChargedRows). */
class ChargedRow extends Model
{
    protected $table = 'service_charged_rows';

    protected $primaryKey = 'service_id';

    public $incrementing = false;

    public $timestamps = false;

    protected $casts = ['service_id' => 'integer', 'show_rows' => 'boolean'];
}
