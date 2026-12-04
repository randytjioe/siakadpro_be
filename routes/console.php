<?php

use Illuminate\Support\Facades\Schedule;

// Data pribadi dari berkas impor tidak disimpan melewati masa simpan (rules/16).
Schedule::command('imports:purge')->hourly();

// VA yang lewat masa berlaku ditandai kedaluwarsa (rules/07 §3).
Schedule::command('finance:expire-virtual-accounts')->everyTenMinutes();
