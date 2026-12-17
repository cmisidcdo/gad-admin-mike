<?php

use App\Http\Controllers\ChangePasswordController;
use App\Http\Controllers\RecycleBin as ControllersRecycleBin;
use App\Http\Controllers\Auth\SignupController;
use App\Livewire\ChangePassword;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Auth; //This is for the `Auth::routes();`
use App\Livewire\DocumentArchiveTable;
use App\Http\Controllers\RecycleBinController;
use App\Livewire\RecycleBin;

use function Termwind\render;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "web" middleware group. Make something great!
|
*/

Route::get('/', function () {
    // return view('welcome');
    return redirect()->route('login');
});

// Auth routes (registration disabled — we use our own signup controller)
Auth::routes(['register' => false]);

// Signup (self-registration with captcha — accounts pending admin activation)
Route::get('/signup', [SignupController::class, 'showForm'])->name('signup')->middleware('guest');
Route::post('/signup', [SignupController::class, 'store'])->name('signup.store')->middleware('guest');
Route::get('/captcha/refresh', [SignupController::class, 'refreshCaptcha'])->name('captcha.refresh');


Route::group(['middleware' => 'auth'], function () {
    // Your authenticated routes go here
    // Route::get('/home', [App\Http\Controllers\HomeController::class, 'index'])->name('home');
    Route::get('/home', [App\Http\Controllers\DashboardController::class, 'index'])->name('home'); // Supposed to be a dashboard. Now, it's home.
    Route::get('/archive', [App\Http\Controllers\ArchiveController::class, 'index'])->name('archive');
    Route::get('/reference', [App\Http\Controllers\ReferenceController::class, 'index'])->name('reference');
    Route::get('/user-administration', [App\Http\Controllers\UserAdministrationController::class, 'index'])->name('user-administration');
    Route::get('/not-yet-submitted', [App\Http\Controllers\NotYetSubmittedController::class, 'index'])->name('not-yet-submitted');
    Route::get('/document-approval', [App\Http\Controllers\DocumentApprovalController::class, 'index'])->name('document-approval');

    // PDF Preview
    Route::get('/preview-pdf/{trans_id}', [DocumentArchiveTable::class, 'previewPdf'])->name('preview-pdf');

    // Download
    Route::get('/download/{trans_id}', [DocumentArchiveTable::class, 'download'])->name('download');

    // Change Password
    Route::get('/change-password', [ChangePasswordController::class, 'index'])->name('change-password');

    // Recycle Bin
    Route::get('/recycle-bin', [RecycleBinController::class, 'index'])->name('change-password');

    // GAD Plan and Budget
    Route::get('/plan-budget', fn () => view('plan-budget.index'))->name('plan-budget');
    Route::get('/plan-budget/{plan}', function (\App\Models\GadPlan $plan) {
        $user = auth()->user();
        if ((int)$user->user_role_id !== 1 && $plan->department_id !== $user->office && $plan->created_by !== $user->id) {
            abort(403, 'Unauthorized access to this office plan.');
        }
        return view('plan-budget.show', compact('plan'));
    })->name('plan-budget.show');
    Route::get('/plan-budget/{plan}/print', function (\App\Models\GadPlan $plan) {
        abort_unless((int) auth()->user()->user_role_id === 1, 403, 'Only GAD/CPDO admin users can print this report.');
        $plan->load(['entries', 'attributedPrograms', 'department', 'creator']);
        return view('plan-budget.print', compact('plan'));
    })->name('plan-budget.print');
    Route::get('/plan-budget/{plan}/excel', function (\App\Models\GadPlan $plan) {
        abort_unless((int) auth()->user()->user_role_id === 1, 403, 'Only GAD/CPDO admin users can download this report.');
        return \App\Services\GadExcelExportService::exportPlan($plan);
    })->name('plan-budget.excel');

    // GAD Accomplishment Report
    Route::get('/accomplishment', fn () => view('accomplishment.index'))->name('accomplishment');
    Route::get('/accomplishment/{report}', function (\App\Models\GadAccomplishment $report) {
        $user = auth()->user();
        if ((int)$user->user_role_id !== 1 && $report->department_id !== $user->office && $report->created_by !== $user->id) {
            abort(403, 'Unauthorized access to this office accomplishment report.');
        }
        return view('accomplishment.show', compact('report'));
    })->name('accomplishment.show');
    Route::get('/accomplishment/{report}/print', function (\App\Models\GadAccomplishment $report) {
        abort_unless((int) auth()->user()->user_role_id === 1, 403, 'Only GAD/CPDO admin users can print this report.');
        $report->load(['entries', 'attributedPrograms', 'department', 'creator']);
        return view('accomplishment.print', compact('report'));
    })->name('accomplishment.print');
    Route::get('/accomplishment/{report}/excel', function (\App\Models\GadAccomplishment $report) {
        abort_unless((int) auth()->user()->user_role_id === 1, 403, 'Only GAD/CPDO admin users can download this report.');
        return \App\Services\GadExcelExportService::exportAccomplishment($report);
    })->name('accomplishment.excel');

    // GAD Attachment Upload (standard multipart POST so it works reliably behind proxies/subdirectories & with XML .xls)
    Route::post('/plan-budget/{plan}/attach', function (\Illuminate\Http\Request $request, \App\Models\GadPlan $plan) {
        $user = auth()->user();
        $isAdmin = (int) $user->user_role_id === 1;
        if (!$isAdmin && $plan->department_id !== $user->office && $plan->created_by !== $user->id) {
            abort(403, 'Unauthorized access.');
        }
        if (!$isAdmin && $plan->status !== 'Encoding process') {
            abort(403, 'Editing is locked.');
        }

        $request->validate([
            'attach_type' => 'required|in:entry,attributed',
            'attach_id' => 'required|integer',
            'file' => 'required|file|max:' . config('gad.upload_max_kb', 10240),
        ]);

        $uploaded = $request->file('file');
        $ext = strtolower($uploaded->getClientOriginalExtension());
        if (!in_array($ext, ['pdf', 'doc', 'docx', 'jpg', 'jpeg', 'png', 'xls', 'xlsx', 'csv'], true)) {
            return redirect()->back()->with('error', 'Unsupported file type. Allowed: PDF, Word, Excel, CSV, JPG, PNG.');
        }

        $row = $request->input('attach_type') === 'entry'
            ? $plan->entries()->findOrFail($request->input('attach_id'))
            : $plan->attributedPrograms()->findOrFail($request->input('attach_id'));

        $safeBase = preg_replace('/[^A-Za-z0-9._-]/', '_', pathinfo($uploaded->getClientOriginalName(), PATHINFO_FILENAME));
        $filename = time() . '_' . ($safeBase ?: 'attachment') . '.' . $ext;
        $row->update(['attachment' => $uploaded->storeAs('gad-plans/' . $plan->id, $filename, 'public')]);

        return redirect()->back()->with('message', 'File attached successfully.');
    })->name('plan-budget.attach');

    Route::post('/accomplishment/{report}/attach', function (\Illuminate\Http\Request $request, \App\Models\GadAccomplishment $report) {
        $user = auth()->user();
        $isAdmin = (int) $user->user_role_id === 1;
        if (!$isAdmin && $report->department_id !== $user->office && $report->created_by !== $user->id) {
            abort(403, 'Unauthorized access.');
        }
        if (!$isAdmin && $report->status !== 'Encoding process') {
            abort(403, 'Editing is locked.');
        }

        $request->validate([
            'attach_type' => 'required|in:entry,attributed',
            'attach_id' => 'required|integer',
            'file' => 'required|file|max:' . config('gad.upload_max_kb', 10240),
        ]);

        $uploaded = $request->file('file');
        $ext = strtolower($uploaded->getClientOriginalExtension());
        if (!in_array($ext, ['pdf', 'doc', 'docx', 'jpg', 'jpeg', 'png', 'xls', 'xlsx', 'csv'], true)) {
            return redirect()->back()->with('error', 'Unsupported file type. Allowed: PDF, Word, Excel, CSV, JPG, PNG.');
        }

        $row = $request->input('attach_type') === 'entry'
            ? $report->entries()->findOrFail($request->input('attach_id'))
            : $report->attributedPrograms()->findOrFail($request->input('attach_id'));

        $safeBase = preg_replace('/[^A-Za-z0-9._-]/', '_', pathinfo($uploaded->getClientOriginalName(), PATHINFO_FILENAME));
        $filename = time() . '_' . ($safeBase ?: 'attachment') . '.' . $ext;
        $row->update(['attachment' => $uploaded->storeAs('gad-accomplishments/' . $report->id, $filename, 'public')]);

        return redirect()->back()->with('message', 'File attached successfully.');
    })->name('accomplishment.attach');

    // GAD Attachment Viewer (serves directly from storage/app/public without needing public/storage symlink)
    Route::get('/gad-attachment/{path}', function (string $path) {
        $path = ltrim(str_replace('\\', '/', $path), '/');

        if (str_contains($path, '..') || !preg_match('#^(gad-plans|gad-accomplishments)/#', $path)) {
            abort(404);
        }

        $disk = \Illuminate\Support\Facades\Storage::disk('public');
        if (!$disk->exists($path)) {
            abort(404);
        }

        $fullPath = $disk->path($path);
        $ext = strtolower(pathinfo($fullPath, PATHINFO_EXTENSION));
        $inlineExts = ['pdf', 'jpg', 'jpeg', 'png', 'gif', 'webp'];

        if (in_array($ext, $inlineExts, true)) {
            return response()->file($fullPath);
        }

        $downloadName = basename($fullPath);
        $headers = [];

        // Handle Excel SpreadsheetML files (including any previously saved with .xml extension)
        if ($ext === 'xls' || ($ext === 'xml' && str_contains((string) file_get_contents($fullPath, false, null, 0, 256), 'Excel.Sheet'))) {
            if ($ext === 'xml') {
                $downloadName = preg_replace('/\.xml$/i', '.xls', $downloadName);
            }
            $headers['Content-Type'] = 'application/vnd.ms-excel';
        }

        return response()->download($fullPath, $downloadName, $headers);
    })->where('path', '.*')->name('gad.attachment');
});

Livewire::setScriptRoute(function ($handle) {
    return Route::get('/gad-admin-beta/livewire/livewire.js', $handle);
});
Livewire::setUpdateRoute(function ($handle) {
    return Route::post('/gad-admin-beta/livewire/update', $handle);
});
