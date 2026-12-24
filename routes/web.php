<?php

use Illuminate\Support\Facades\Route;

Route::view('/', 'booking')->withoutMiddleware('web');
