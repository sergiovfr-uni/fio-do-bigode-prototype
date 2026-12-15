<?php
use Illuminate\Support\Facades\Route;
Route::get('/', fn () => redirect('/live.html'));
Route::get('/admin', fn () => redirect('/admin/index.html'));
Route::get('/parceiro-juridico', fn () => redirect('/parceiro-juridico/index.html'.(request()->getQueryString() ? '?'.request()->getQueryString() : '')));
Route::get('/parceiro-juridico/acesso', fn () => redirect('/parceiro-juridico/acesso/index.html'));
Route::get('/parceiro-juridico/painel', fn () => redirect('/parceiro-juridico/painel/index.html'));
