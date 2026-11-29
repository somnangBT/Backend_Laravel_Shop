<?php

namespace App\Http\Controllers;

use App\Models\SlideHero;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

class SlideHeroController extends Controller
{
    /**
     * Display a listing of the slide heroes.
     */
    public function index(Request $request)
    {
        $query = SlideHero::query();
        if ($request->has('search') && $request->search) {
            $query->where('main_title', 'like', '%' . $request->search . '%');
        }
        $slides = $query->paginate(10);
        return view('slide.index', compact('slides'));
    }

    /**
     * Show the form for creating a new slide hero.
     */
    public function create()
    {
        return view('slide.create');
    }

    /**
     * Store a newly created slide hero in storage.
     */
    public function store(Request $request)
    {
        $this->normalizeSlideUrlInputs($request);

        $validator = Validator::make($request->all(), $this->slideValidationRules());

        if ($validator->fails()) {
            return redirect()->back()->withErrors($validator)->withInput();
        }

        $data = $this->resolveSlideMedia($request, $validator->validated());

        SlideHero::create($data);

        return redirect()->route('slide-heroes.index')->with('success', 'Slide created successfully');
    }

    /**
     * Display the specified slide hero.
     */
    public function show($id)
    {
        $slide = SlideHero::findOrFail($id);
        return view('slide.show', compact('slide'));
    }

    /**
     * Show the form for editing the specified slide hero.
     */
    public function edit($id)
    {
        $slide = SlideHero::findOrFail($id);
        return view('slide.edit', compact('slide'));
    }

    /**
     * Update the specified slide hero in storage.
     */
    public function update(Request $request, $id)
    {
        $slide = SlideHero::findOrFail($id);
        $this->normalizeSlideUrlInputs($request);

        $validator = Validator::make($request->all(), $this->slideValidationRules());

        if ($validator->fails()) {
            return redirect()->back()->withErrors($validator)->withInput();
        }

        $data = $this->resolveSlideMedia($request, $validator->validated(), $slide);

        $slide->update($data);

        return redirect()->route('slide-heroes.index')->with('success', 'Slide updated successfully');
    }

    /**
     * Remove the specified slide hero from storage.
     */
    public function destroy($id)
    {
        $slide = SlideHero::findOrFail($id);
        foreach (['image1', 'image2', 'image3'] as $imageField) {
            if ($slide->$imageField && !filter_var($slide->$imageField, FILTER_VALIDATE_URL)) {
                Storage::disk('public')->delete($slide->$imageField);
            }
        }
        $slide->delete();
        return redirect()->route('slide-heroes.index')->with('success', 'Slide deleted successfully');
    }

    // ===== API METHODS =====
    
    /**
     * API: Display a listing of slide heroes.
     */
    public function indexApi(Request $request)
    {
        try {
            $perPage = $request->get('per_page', 10);
            $search = $request->get('search');
            
            $query = SlideHero::query();
            
            if ($search) {
                $query->where('main_title', 'like', '%' . $search . '%')
                      ->orWhere('description', 'like', '%' . $search . '%');
            }
            
            $slides = $query->orderBy('created_at', 'desc')->paginate($perPage);
            
            return response()->json([
                'status' => 'success',
                'data' => $slides->items(),
                'pagination' => [
                    'current_page' => $slides->currentPage(),
                    'last_page' => $slides->lastPage(),
                    'per_page' => $slides->perPage(),
                    'total' => $slides->total(),
                    'from' => $slides->firstItem(),
                    'to' => $slides->lastItem(),
                ]
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to fetch slides',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * API: Store a newly created slide hero.
     */
    public function storeApi(Request $request)
    {
        $this->normalizeSlideUrlInputs($request);

        $validator = Validator::make($request->all(), array_merge($this->slideValidationRules(), [
            'is_active' => 'nullable|boolean',
        ]));

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], 422);
        }

        try {
            $data = $this->resolveSlideMedia($request, $validator->validated());

            $slide = SlideHero::create($data);

            return response()->json([
                'status' => 'success',
                'message' => 'Slide created successfully',
                'data' => $slide
            ], 201);

        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to create slide',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * API: Display the specified slide hero.
     */
    public function showApi($id)
    {
        try {
            $slide = SlideHero::findOrFail($id);
            
            return response()->json([
                'status' => 'success',
                'data' => $slide
            ]);

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Slide not found'
            ], 404);
        }
    }

    /**
     * API: Update the specified slide hero.
     */
    public function updateApi(Request $request, $id)
    {
        try {
            $slide = SlideHero::findOrFail($id);
            $this->normalizeSlideUrlInputs($request);

            $validator = Validator::make($request->all(), array_merge($this->slideValidationRules(), [
                'is_active' => 'nullable|boolean',
            ]));

            if ($validator->fails()) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Validation failed',
                    'errors' => $validator->errors()
                ], 422);
            }

            $data = $this->resolveSlideMedia($request, $validator->validated(), $slide);

            $slide->update($data);

            return response()->json([
                'status' => 'success',
                'message' => 'Slide updated successfully',
                'data' => $slide->fresh()
            ]);

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Slide not found'
            ], 404);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to update slide',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * API: Remove the specified slide hero.
     */
    public function destroyApi($id)
    {
        try {
            $slide = SlideHero::findOrFail($id);

            // Delete associated files
            foreach (['image1', 'image2', 'image3'] as $imageField) {
                if ($slide->$imageField && !filter_var($slide->$imageField, FILTER_VALIDATE_URL)) {
                    Storage::disk('public')->delete($slide->$imageField);
                }
            }

            $slide->delete();

            return response()->json([
                'status' => 'success',
                'message' => 'Slide deleted successfully'
            ]);

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Slide not found'
            ], 404);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to delete slide',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * API: Get active slides only.
     */
    public function activeApi()
    {
        try {
            $slides = SlideHero::where('is_active', true)
                               ->orderBy('created_at', 'desc')
                               ->get();

            return response()->json([
                'status' => 'success',
                'data' => $slides
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to fetch active slides',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * API: Bulk delete slides.
     */
    public function bulkDeleteApi(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'ids' => 'required|array',
            'ids.*' => 'integer|exists:slide_heroes,id'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], 422);
        }

        try {
            $slides = SlideHero::whereIn('id', $request->ids)->get();
            
            foreach ($slides as $slide) {
                // Delete associated files
                foreach (['image1', 'image2', 'image3'] as $imageField) {
                    if ($slide->$imageField && !filter_var($slide->$imageField, FILTER_VALIDATE_URL)) {
                        Storage::disk('public')->delete($slide->$imageField);
                    }
                }
                $slide->delete();
            }

            return response()->json([
                'status' => 'success',
                'message' => count($request->ids) . ' slides deleted successfully'
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to delete slides',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * API: Toggle slide status.
     */
    public function toggleStatusApi($id)
    {
        try {
            $slide = SlideHero::findOrFail($id);
            $slide->is_active = !$slide->is_active;
            $slide->save();

            return response()->json([
                'status' => 'success',
                'message' => 'Slide status updated successfully',
                'data' => $slide
            ]);

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Slide not found'
            ], 404);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to toggle slide status',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Shared validation rules supporting both images and MP4/WebM/YouTube/iframe video links.
     */
    private function slideValidationRules(): array
    {
        return [
            'main_title' => 'required|string|max:255',
            'description' => 'required|string',
            'image1' => 'nullable|file|mimes:jpeg,png,jpg,gif,webp,mp4,webm,mov|max:20480',
            'image1_url' => 'nullable|url|max:1500',
            'image2' => 'nullable|file|mimes:jpeg,png,jpg,gif,webp,mp4,webm,mov|max:20480',
            'image2_url' => 'nullable|url|max:1500',
            'image3' => 'nullable|file|mimes:jpeg,png,jpg,gif,webp,mp4,webm,mov|max:20480',
            'image3_url' => 'nullable|url|max:1500',
        ];
    }

    /**
     * Extract clean http(s) src URL if an admin pastes a full <iframe> snippet.
     */
    private function normalizeSlideUrlInputs(Request $request): void
    {
        $updates = [];
        foreach (['image1_url', 'image2_url', 'image3_url'] as $urlField) {
            if (!$request->filled($urlField)) {
                continue;
            }
            $raw = trim((string) $request->input($urlField));
            if (stripos($raw, '<iframe') !== false && preg_match('/src\s*=\s*["\']([^"\']+)["\']/i', $raw, $matches)) {
                $raw = html_entity_decode(trim($matches[1]), ENT_QUOTES, 'UTF-8');
            }
            if (str_starts_with($raw, '//')) {
                $raw = 'https:' . $raw;
            }
            $raw = $this->resolvePinterestPinMedia($raw);
            $updates[$urlField] = $raw;
        }
        if (!empty($updates)) {
            $request->merge($updates);
        }
    }

    /**
     * Resolve uploaded image/video files and URL links cleanly for create and update.
     */
    private function resolveSlideMedia(Request $request, array $data, ?SlideHero $existing = null): array
    {
        foreach (['image1', 'image2', 'image3'] as $imageField) {
            $type = $request->input("{$imageField}_type");
            $urlVal = trim((string) $request->input("{$imageField}_url", ''));

            if ($request->hasFile($imageField) && $type === 'file') {
                if ($existing && $existing->$imageField && !filter_var($existing->$imageField, FILTER_VALIDATE_URL)) {
                    Storage::disk('public')->delete($existing->$imageField);
                }
                $data[$imageField] = $request->file($imageField)->store('slides', 'public');
            } elseif ($urlVal !== '' && $type === 'url') {
                if ($existing && $existing->$imageField && !filter_var($existing->$imageField, FILTER_VALIDATE_URL)) {
                    Storage::disk('public')->delete($existing->$imageField);
                }
                $data[$imageField] = $urlVal;
            } else {
                $data[$imageField] = $existing ? $existing->$imageField : null;
            }

            unset($data["{$imageField}_url"]);
        }

        return $data;
    }

    /**
     * Resolve a Pinterest pin page or pin.it short link into direct MP4/image media.
     */
    private function resolvePinterestPinMedia(string $url): string
    {
        $pinId = null;
        try {
            $chromeHeaders = [
                'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
                'Accept-Language' => 'en-US,en;q=0.9',
            ];

            if (preg_match('#^https?://pin\.it/[A-Za-z0-9]+#i', $url)) {
                $headResp = Http::connectTimeout(4)->timeout(8)->withHeaders($chromeHeaders)->get($url);
                $effectiveUrl = (string) ($headResp->effectiveUri() ?? '');
                if ($effectiveUrl && preg_match('#pinterest\.[a-z.]+/pin/(\d+)#i', $effectiveUrl, $m)) {
                    $pinId = $m[1];
                }
            } elseif (preg_match('#(?:pinterest\.[a-z.]+/pin/|assets\.pinterest\.com/ext/embed\.html\?[^\#]*id=)(\d+)#i', $url, $m)) {
                $pinId = $m[1];
            }

            if (!$pinId) {
                return $url;
            }

            $pinPageUrl = "https://www.pinterest.com/pin/{$pinId}/";
            $embedUrl = "https://assets.pinterest.com/ext/embed.html?id={$pinId}";

            foreach ([$pinPageUrl, $embedUrl] as $targetUrl) {
                try {
                    $resp = Http::connectTimeout(4)->timeout(10)->withHeaders($chromeHeaders)->get($targetUrl);
                    if ($resp->successful()) {
                        $resolved = $this->extractMediaFromPinterestHtml($resp->body());
                        if ($resolved !== null) {
                            return $resolved;
                        }
                    }
                } catch (\Throwable $inner) {
                    continue;
                }
            }

            return $embedUrl;
        } catch (\Throwable $e) {
            return $pinId ? "https://assets.pinterest.com/ext/embed.html?id={$pinId}" : $url;
        }
    }

    /**
     * Extract direct H.264 MP4 or full-res image URL from fetched Pinterest HTML.
     */
    private function extractMediaFromPinterestHtml(string $html): ?string
    {
        // Prefer H.264 MP4 (expMp4) for widest Chrome + Safari compatibility
        if (preg_match('#https://[^"\'\s\\\\<>]*expMp4[^"\'\s\\\\<>]*\.mp4(?:\?[^"\'\s\\\\<>]*)?#i', $html, $mp4Match)) {
            return html_entity_decode($mp4Match[0], ENT_QUOTES, 'UTF-8');
        }

        if (preg_match('#https://[^"\'\s\\\\<>]+\.mp4(?:\?[^"\'\s\\\\<>]*)?#i', $html, $anyMp4Match)) {
            return html_entity_decode($anyMp4Match[0], ENT_QUOTES, 'UTF-8');
        }

        if (preg_match('#https://i\.pinimg\.com/(?:originals|736x|564x)/[^"\'\s\\\\<>]+\.(?:jpg|jpeg|png|webp)#i', $html, $imgMatch)) {
            return html_entity_decode($imgMatch[0], ENT_QUOTES, 'UTF-8');
        }

        return null;
    }
}