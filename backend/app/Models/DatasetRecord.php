<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Which dataset row became which account (see dataset:import / dataset:remove). */
class DatasetRecord extends Model
{
    protected $fillable = [
        'dataset', 'record_type', 'dataset_id', 'source', 'source_id', 'user_id', 'action', 'payload',
    ];

    protected $casts = [
        'payload' => 'array',
    ];
}
