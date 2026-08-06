<?php

use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::view('/pay', 'mpesa.pay')->name('mpesa.pay');
