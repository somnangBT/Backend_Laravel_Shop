<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\Category;
use App\Models\Cart;
use App\Models\OrderItem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ProductController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth')->except(['indexApi', 'showApi', 'updateApi', 'destroyApi']);
    }

    public function index(Request $request)
    {
        $query = Product::with('category');

        if ($request->has('search') && $request->search !== '') {
            $search = $request->search;
            // ចងវាជា Group Closure ដើម្បីការពារសុវត្ថិភាពការ Query
            $query->where(function($q) use ($search) {
                $q->where('pro_name', 'like', "%$search%")
                  ->orWhere('pro_code', 'like', "%$search%");
            });
        }

        $products = $query->paginate(10)->appends(['search' => $request->search]);
        $categories = \Illuminate\Support\Facades\Cache::remember('all_categories', 3600, function () {
            return Category::all();
        });

        return view('products.index', compact('products', 'categories'));
    }

    public function create()
    {
        $categories = \Illuminate\Support\Facades\Cache::remember('all_categories', 3600, function () {
            return Category::all();
        });
        return view('products.create', compact('categories'));
    }
    public function searchApi(Request $request)
    {
        $keyword = $request->query('q');
        $products = Product::with('category')
            ->where(function($q) use ($keyword) {
                $q->where('pro_name', 'LIKE', "%{$keyword}%")
                  ->orWhere('pro_code', 'LIKE', "%{$keyword}%");
            })
            ->get()
            ->map(function ($product) {
                if ($product->image && !filter_var($product->image, FILTER_VALIDATE_URL)) {
                    $product->image = Storage::url($product->image);
                }
                return $product;
            });

        return response()->json([
            'status' => 'success',
            'data' => $products
        ]);
    }
    
    public function store(Request $request)
    {
        $validated = $request->validate([
            'pro_code' => ['required', 'string', 'max:255', Rule::unique('products', 'pro_code')->whereNull('deleted_at')],
            'pro_name' => ['required', 'string', 'max:255'],
            'category_id' => ['required', 'exists:categories,cat_id'], // ប្តូរទៅជា required ដើម្បីការពារ Error null
            'qty' => ['required', 'integer', 'min:0'],
            'price' => ['required', 'numeric', 'min:0'],
            'description' => ['nullable', 'string'],
            'discount' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'image' => ['nullable', 'image', 'mimes:jpeg,png,jpg,gif', 'max:2048'],
            'image_url' => ['nullable', 'url'],
        ]);

        // គណនាតម្លៃដែលបានបញ្ចុះរួច (Discounted Price)
        $validated['discount'] = !empty($validated['discount']) ? (float) $validated['discount'] : 0;
        $validated['discounted_price'] = $validated['price'] * (1 - $validated['discount'] / 100);

        // គ្រប់គ្រងការរក្សាទុករូបភាព (Support Cloud Upload ស្វ័យប្រវត្តិ)
        if ($request->filled('image_url')) {
            $validated['image'] = $request->image_url;
        } elseif ($request->hasFile('image')) {
            $cloudUrl = $this->uploadToCloud($request->file('image'));
            $validated['image'] = $cloudUrl ?: $request->file('image')->store('products', 'public');
        } else {
            $validated['image'] = null;
        }

        Product::create($validated);

        if (str_contains((string) url()->previous(), '/products/create')) {
            return redirect()->route('products.index')->with('success', 'Product added successfully');
        }

        return redirect()->back()->with('success', 'Product added successfully');
    }

    public function show(Product $product)
    {
        return view('products.show', compact('product'));
    }

    public function edit(Product $product)
    {
        $categories = \Illuminate\Support\Facades\Cache::remember('all_categories', 3600, function () {
            return Category::all();
        });
        return view('products.edit', compact('product', 'categories'));
    }

    public function update(Request $request, Product $product)
    {
        $validated = $request->validate([
            'pro_code' => ['required', 'string', 'max:255', Rule::unique('products', 'pro_code')->ignore($product->pro_id, 'pro_id')->whereNull('deleted_at')],
            'pro_name' => ['required', 'string', 'max:255'],
            'category_id' => ['required', 'exists:categories,cat_id'], // ប្តូរទៅជា required
            'qty' => ['required', 'integer', 'min:0'],
            'price' => ['required', 'numeric', 'min:0'],
            'description' => ['nullable', 'string'],
            'discount' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'image' => ['nullable', 'image', 'mimes:jpeg,png,jpg,gif', 'max:2048'],
            'image_url' => ['nullable', 'url'],
        ]);

        $validated['discount'] = !empty($validated['discount']) ? (float) $validated['discount'] : 0;
        $validated['discounted_price'] = $validated['price'] * (1 - $validated['discount'] / 100);

        if ($request->filled('image_url')) {
            if ($product->image && !filter_var($product->image, FILTER_VALIDATE_URL)) {
                Storage::disk('public')->delete($product->image);
            }
            $validated['image'] = $request->image_url;
        } elseif ($request->hasFile('image')) {
            if ($product->image && !filter_var($product->image, FILTER_VALIDATE_URL)) {
                Storage::disk('public')->delete($product->image);
            }
            $cloudUrl = $this->uploadToCloud($request->file('image'));
            $validated['image'] = $cloudUrl ?: $request->file('image')->store('products', 'public');
        } else {
            $validated['image'] = $product->image; 
        }

        $product->update($validated);

        return redirect()->route('products.index')->with('success', 'Product updated successfully.');
    }

    public function quickPrice(Request $request, Product $product)
    {
        $validated = $request->validate([
            'price' => ['required', 'numeric', 'min:0'],
            'discount' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ]);

        $discount = !empty($validated['discount']) ? (float) $validated['discount'] : 0;

        $product->update([
            'price' => $validated['price'],
            'discount' => $discount,
            'discounted_price' => $validated['price'] * (1 - $discount / 100),
        ]);

        return redirect()->route('products.index')->with('success', "Price updated for {$product->pro_name}.");
    }

    public function destroy(Product $product)
    {
        $redirectTo = str_contains((string) url()->previous(), '/dashboard')
            ? route('dashboard')
            : route('products.index');

        try {
            $result = $this->deleteProductSafely($product);
            return redirect()->to($redirectTo)
                ->with('success', $result['message']);
        } catch (\Throwable $e) {
            Log::error('Product delete failed for #' . $product->pro_id . ': ' . $e->getMessage());
            return redirect()->to($redirectTo)
                ->with('error', 'Failed to delete product: ' . $e->getMessage());
        }
    }

    private function deleteProductSafely(Product $product): array
    {
        $localImage = null;
        $archived = false;

        DB::transaction(function () use ($product, &$localImage, &$archived) {
            Cart::where('product_id', $product->pro_id)->delete();

            $hasOrders = OrderItem::where('product_id', $product->pro_id)->exists();
            if ($hasOrders) {
                $suffix = '__del_' . $product->pro_id . '_' . time();
                $product->pro_code = Str::limit($product->pro_code, 255 - strlen($suffix), '') . $suffix;
                $product->save();
                $product->delete();
                $archived = true;
            } else {
                if ($product->image && !filter_var($product->image, FILTER_VALIDATE_URL)) {
                    $localImage = $product->image;
                }
                $product->forceDelete();
            }
        });

        if ($localImage) {
            try {
                Storage::disk('public')->delete($localImage);
            } catch (\Throwable $e) {
                Log::warning('Could not delete local image ' . $localImage . ': ' . $e->getMessage());
            }
        }

        return [
            'archived' => $archived,
            'message' => $archived
                ? 'Product removed from shop catalog (order history preserved).'
                : 'Product deleted successfully.',
        ];
    }

    // ==================== API Methods ====================
    
    public function indexApi(Request $request)
    {
        $query = Product::with('category');

        if ($request->has('search') && $request->search !== '') {
            $search = $request->search;
            $query->where(function($q) use ($search) {
                $q->where('pro_name', 'like', "%$search%")
                  ->orWhere('pro_code', 'like', "%$search%");
            });
        }

        $products = $query->get()->map(function ($product) {
            if ($product->image && !filter_var($product->image, FILTER_VALIDATE_URL)) {
                $product->image = Storage::url($product->image);
            }
            return $product;
        });

        return response()->json([
            'status' => 'success',
            'data' => $products,
        ], 200);
    }

    public function showApi($id)
    {
        $product = Product::with('category')->findOrFail($id);
        if ($product->image && !filter_var($product->image, FILTER_VALIDATE_URL)) {
            $product->image = Storage::url($product->image);
        }

        return response()->json([
            'status' => 'success',
            'data' => $product,
        ], 200);
    }

    private function denyUnlessAdmin()
    {
        $user = Auth::guard('sanctum')->user() ?? Auth::user();
        if (!$user || !$user->isAdmin()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Forbidden. Admin privileges required.',
            ], 403);
        }

        return null;
    }

    public function updateApi(Request $request, $id)
    {
        if ($resp = $this->denyUnlessAdmin()) {
            return $resp;
        }

        $product = Product::findOrFail($id);

        $validator = Validator::make($request->all(), [
            'pro_code' => ['required', 'string', 'max:255', Rule::unique('products', 'pro_code')->ignore($id, 'pro_id')->whereNull('deleted_at')],
            'pro_name' => ['required', 'string', 'max:255'],
            'category_id' => ['required', 'exists:categories,cat_id'], // ប្តូរទៅជា required
            'qty' => ['required', 'integer', 'min:0'],
            'price' => ['required', 'numeric', 'min:0'],
            'description' => ['nullable', 'string'],
            'discount' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'image' => ['nullable', 'image', 'mimes:jpeg,png,jpg,gif', 'max:2048'],
            'image_url' => ['nullable', 'url'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        $validated = $validator->validated();
        $validated['discount'] = !empty($validated['discount']) ? (float) $validated['discount'] : 0;
        $validated['discounted_price'] = $validated['price'] * (1 - $validated['discount'] / 100);

        if ($request->filled('image_url')) {
            if ($product->image && !filter_var($product->image, FILTER_VALIDATE_URL)) {
                Storage::disk('public')->delete($product->image);
            }
            $validated['image'] = $request->image_url;
        } elseif ($request->hasFile('image')) {
            if ($product->image && !filter_var($product->image, FILTER_VALIDATE_URL)) {
                Storage::disk('public')->delete($product->image);
            }
            $cloudUrl = $this->uploadToCloud($request->file('image'));
            $validated['image'] = $cloudUrl ?: $request->file('image')->store('products', 'public');
        } else {
            $validated['image'] = $product->image; 
        }

        $product->update($validated);

        if ($product->image && !filter_var($product->image, FILTER_VALIDATE_URL)) {
            $product->image = Storage::url($product->image);
        }

        return response()->json([
            'status' => 'success',
            'data' => $product,
            'message' => 'Product updated successfully.',
        ], 200);
    }

    public function destroyApi($id)
    {
        if ($resp = $this->denyUnlessAdmin()) {
            return $resp;
        }

        $product = Product::findOrFail($id);

        try {
            $result = $this->deleteProductSafely($product);
            return response()->json([
                'status' => 'success',
                'archived' => $result['archived'],
                'message' => $result['message'],
            ], 200);
        } catch (\Throwable $e) {
            Log::error('API product delete failed for #' . $product->pro_id . ': ' . $e->getMessage());
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to delete product.',
            ], 500);
        }
    }

    /**
     * Upload an image to Free Cloud Storage (ImgBB) if configured.
     * Returns permanent public image URL, or null if failed / not configured.
     */
    protected function uploadToCloud($imageFile)
    {
        $apiKey = env('IMGBB_API_KEY');
        if (!$apiKey) {
            return null;
        }

        try {
            $response = Http::withHeaders([
                'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
            ])->asForm()->timeout(30)->post('https://api.imgbb.com/1/upload', [
                'key' => $apiKey,
                'image' => base64_encode(file_get_contents($imageFile->getRealPath())),
            ]);

            if ($response->successful() && isset($response['data']['url'])) {
                return $response['data']['url'];
            }

            Log::warning('ImgBB upload response error: ' . json_encode($response->json()));
        } catch (\Exception $e) {
            Log::error('ImgBB cloud upload exception: ' . $e->getMessage());
        }

        return null;
    }
}