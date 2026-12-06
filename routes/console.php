<?php
use Illuminate\Support\Facades\Artisan;
Artisan::command('about:builder', function () { $this->comment('AI Builds My Website'); })->purpose('Show the site builder name');
