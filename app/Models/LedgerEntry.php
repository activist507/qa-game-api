<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LedgerEntry extends Model
{
    // Only ever written by the Ledger service.
    protected $guarded = [];
}
