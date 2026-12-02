<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\SlideHeroController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\EmployeeController;
use App\Http\Controllers\MessageController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ProjectController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\SettingController;
use App\Http\Controllers\PurchaseController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\ClientController;

// ==========================================
// Public Routes (No Authentication Required)
// ==========================================
Route::middleware('guest')->group(function () {
    Route::get('/', function () {
        return view('auth.login');
    })->name('welcome');

    Route::get('/login', function () {
        return view('auth.login');
    })->name('login');

    Route::post('/login', [AuthController::class, 'login'])->name('login.submit');

    Route::get('/register', function () {
        return view('auth.register');
    })->name('register');

    Route::post('/register', [AuthController::class, 'register'])->name('register.submit');
});

// ==========================================
// Authenticated Routes (Admin Only)
// ==========================================
Route::middleware(['auth', 'admin'])->group(function () {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

    // Slide Hero Routes
    Route::resource('slide-heroes', SlideHeroController::class);

    // Order Requests Routes
    Route::get('/orders', [OrderController::class, 'index'])->name('orders.index');
    Route::get('/orders/live-pulse', [OrderController::class, 'livePulse'])->name('orders.live-pulse');
    Route::get('/orders/kitchen', [OrderController::class, 'kitchen'])->name('orders.kitchen');
    Route::post('/orders/{order}/status', [OrderController::class, 'updateStatus'])->name('orders.update-status');
    Route::post('/orders/{order}/approve', [OrderController::class, 'approveForDelivery'])->name('orders.approve');

    // Cart/Order Routes (បងអាចប្ដូរ PurchaseController ទៅ OrderController ទាំងអស់ក៏បានបើចង់)
    Route::get('/cart', [PurchaseController::class, 'index'])->name('cart.index');
    Route::get('/cart/create', [OrderController::class, 'create'])->name('cart.create');
    Route::post('/cart', [OrderController::class, 'store'])->name('cart.store');
    Route::get('/cart/{order}', [OrderController::class, 'show'])->name('cart.show');
    Route::get('/cart/{order}/edit', [OrderController::class, 'edit'])->name('cart.edit');
    Route::put('/cart/{order}', [OrderController::class, 'update'])->name('cart.update');
    Route::delete('/cart/{order}', [OrderController::class, 'destroy'])->name('cart.destroy');

    // Category Routes (ដាក់ Custom Route នៅពីលើ Resource ដើម្បីកុំឲ្យជាន់គ្នា)
    Route::get('/categories/search', [CategoryController::class, 'search'])->name('categories.search');
    Route::get('/categories/trashed', [CategoryController::class, 'trashed'])->name('categories.trashed');
    Route::get('/categories/{category}/delete', [CategoryController::class, 'delete'])->name('categories.delete');
    Route::put('/categories/{category}/restore', [CategoryController::class, 'restore'])->name('categories.restore');
    Route::resource('categories', CategoryController::class);

    // Other Resource Routes
    Route::post('/products/{product}/quick-price', [ProductController::class, 'quickPrice'])->name('products.quick-price');
    Route::resource('products', ProductController::class);
    Route::resource('employees', EmployeeController::class);
    Route::resource('clients', ClientController::class); // រៀបចំបញ្ចូលមកក្នុង Admin Group ឲ្យមានរបៀបរៀបរយ
    // Customer Report Routes (Daily, Monthly, Yearly & Excel Export)
    Route::get('/reports/customers', [ReportController::class, 'customerReport'])->name('reports.customers');
    Route::get('/reports/customers/export', [ReportController::class, 'exportCustomerReport'])->name('reports.customers.export');
    
    // Sales & Revenue Report Routes (Daily, Monthly, Yearly & Excel Export)
    Route::get('/reports/sales', [ReportController::class, 'salesReport'])->name('reports.sales');
    Route::get('/reports/sales/export', [ReportController::class, 'exportSalesReport'])->name('reports.sales.export');

    // User & Role Management Routes (Admin Only)
    Route::middleware(['role:admin'])->group(function () {
        Route::get('/users', [AuthController::class, 'userIndex'])->name('users.index');
        Route::put('/users/{user}/role', [AuthController::class, 'updateRole'])->name('users.update-role');
    });
    Route::resource('reports', ReportController::class);
    Route::resource('projects', ProjectController::class)->except(['show']);

    Route::get('/profile', function () {
        return view('develop.index');
    })->name('profile');

    // Message Routes
    Route::get('/messages', [MessageController::class, 'index'])->name('messages.index');
    Route::get('/messages/create', [MessageController::class, 'create'])->name('messages.create');
    Route::post('/messages', [MessageController::class, 'store'])->name('messages.store');

    // Settings Routes
    Route::get('/settings', [SettingController::class, 'index'])->name('settings.index');
    Route::put('/settings', [SettingController::class, 'update'])->name('settings.update');
    Route::post('/settings/toggle-theme', [SettingController::class, 'toggleTheme'])->name('settings.toggle-theme');

    // Home Redirect
    Route::get('/home', function () {
        return redirect()->route('products.index');
    })->name('home');
});

// Public Storage Route for uploaded assets (Serverless support)
Route::get('/storage/{path}', function ($path) {
    $paths = [
        config('filesystems.disks.public.root') . '/' . $path,
        storage_path('app/public/' . $path),
        public_path('storage/' . $path),
    ];
    foreach ($paths as $file) {
        if (file_exists($file) && !is_dir($file)) {
            return response()->file($file);
        }
    }
    abort(404);
})->where('path', '.*');
