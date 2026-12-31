<?php

use App\Http\Controllers\ToolController;
use App\Http\Middleware\AuthenticateRunToken;
use App\Tools\Tool;
use Illuminate\Support\Facades\Route;

Route::prefix('internal/v1/tools')->middleware(AuthenticateRunToken::class)->group(function (): void {
    foreach ([Tool::ThemeStats, Tool::ComparePeriods, Tool::SearchComments, Tool::GetComment, Tool::RelatedThemes] as $tool) {
        Route::post($tool->value, ToolController::class)->name('tool.'.$tool->value);
    }
});
