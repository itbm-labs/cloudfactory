<?php

use App\Http\Controllers\Api\DatabaseDumpController;
use Illuminate\Support\Facades\Route;

// The dumps of a database: an export to download, and the import of a dump file
// (docs/databases.md). A download link needs databases:write, because a dump has all the data
// of the database.
Route::middleware(['signed-in', 'scope:databases'])->group(function () {
    Route::get('websites/{websiteId}/databases/{databaseId}/dumps', [DatabaseDumpController::class, 'index']);
    Route::post('websites/{websiteId}/databases/{databaseId}/dumps', [DatabaseDumpController::class, 'store'])->middleware('throttle:20,1,post-websites-x-databases-x-dumps');
    Route::get('websites/{websiteId}/databases/{databaseId}/dumps/{dumpId}/download-link', [DatabaseDumpController::class, 'downloadLink'])->middleware(['throttle:30,1,get-websites-x-databases-x-dumps-x-download-link', 'scope:databases:write']);
    Route::delete('websites/{websiteId}/databases/{databaseId}/dumps/{dumpId}', [DatabaseDumpController::class, 'destroy']);
    Route::post('websites/{websiteId}/databases/{databaseId}/imports', [DatabaseDumpController::class, 'storeImport'])->middleware('throttle:20,1,post-websites-x-databases-x-imports');
    Route::put('websites/{websiteId}/databases/{databaseId}/imports/{dumpId}/parts', [DatabaseDumpController::class, 'upload']);
    Route::post('websites/{websiteId}/databases/{databaseId}/imports/{dumpId}/start', [DatabaseDumpController::class, 'start'])->middleware('throttle:20,1,post-websites-x-databases-x-imports-x-start');
});

// The download of the file of an export. The signature of the link is the only credential
// (DatabaseDumpController::downloadLink).
Route::get('database-dump-downloads/{id}', [DatabaseDumpController::class, 'download'])->name('database-dump-download')
    ->middleware(['signed:relative', 'throttle:30,1,get-database-dump-downloads-x']);
