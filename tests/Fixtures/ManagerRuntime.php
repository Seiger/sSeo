<?php

use Illuminate\Container\Container;
use Illuminate\Http\Request;

// Supply only the Core helpers missing in standalone Composer installations.
if (!function_exists('evo')) {
    function evo() { return $GLOBALS['evo']; }
}
if (!function_exists('app')) {
    function app($key = null) { return $key === null ? Container::getInstance() : Container::getInstance()->make($key); }
}
if (!function_exists('request')) {
    function request(): Request { return app('request'); }
}
if (!function_exists('config')) {
    function config(string $key, mixed $default = null): mixed { return app('config')->get($key, $default); }
}
if (!function_exists('__')) {
    function __(string $key): string { return $key; }
}
