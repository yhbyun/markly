<?php

use Illuminate\Support\Facades\Route;

// Part 1 only wires the frontend: the forms start working in part 2.
Route::redirect('/', '/login');
Route::inertia('/login', 'Login');
Route::inertia('/signup', 'Signup');
