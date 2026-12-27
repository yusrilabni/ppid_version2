<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Slider;
use App\Models\Berita;
use App\Models\Galeri;
use App\Models\Statistik;
use App\Models\Informasi;
use App\Models\SubStandarLayanan;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use App\Models\Setting; // Import the Setting model

use Intervention\Image\ImageManager;
use Intervention\Image\Drivers\Gd\Driver;
use App\Models\ProfilPpid;
use App\Models\Official;
use App\Helpers\GeneralHelper;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Carbon\Carbon;

class FrontendController extends Controller
{
    /**
     * Display the home page.
     */
    public function home()
    {
        $this->recordVisit(); // Record a visit when the home page is accessed.

        $sliders = Cache::remember('home_sliders', 3600, function () {
            $items = Slider::where('active', true)->orderBy('order', 'asc')->get();
            foreach ($items as $slider) {
                $slider->informasi = Informasi::where('title', $slider->title)->first();
            }
            return $items;
        });

        $berita = Cache::remember('berita_home_latest', 3600, function () {
            return Berita::where('published', true)->orderBy('created_at', 'desc')->take(6)->get();
        });

        $galeri = Cache::remember('galeri_home_pinned', 3600, function () {
            return Galeri::orderBy('is_pinned', 'desc')->orderBy('created_at', 'desc')->take(8)->get();
        });
        
        // --- START of Statistics Logic ---
        $frontendStats = Cache::remember('home_stats', 3600, function () {
            $informasiBerkalaCount = Informasi::where('category', 'Informasi Berkala')->count();
            $informasiSetiapSaatCount = Informasi::where('category', 'Informasi Setiap Saat')->count();
            $informasiSertaMertaCount = Informasi::where('category', 'Informasi Serta Merta')->count();
            $informasiDikecualikanCount = Informasi::where('category', 'Informasi Dikecualikan')->count();
            $totalInformasi = $informasiBerkalaCount + $informasiSetiapSaatCount + $informasiSertaMertaCount + $informasiDikecualikanCount;

            return [
                'informasi' => [
                    'berkala' => $informasiBerkalaCount,
                    'setiap_saat' => $informasiSetiapSaatCount,
                    'serta_merta' => $informasiSertaMertaCount,
                    'total' => $totalInformasi,
                ],
                'galeri' => Galeri::count(),
                'permohonan' => \App\Models\PermohonanInformasi::count(),
                'survey_responses' => \App\Models\SurveyResponse::count(),
            ];
        });
        // --- END of Statistics Logic ---

        // --- START of Contact Info Logic ---
        $contactInfo = Cache::remember('contact_info_active', 86400, function () {
            $profilPpid = ProfilPpid::where('status', true)->first();
            return [
                'address' => $profilPpid->address ?? 'Alamat belum diatur',
                'phone' => $profilPpid->phone ?? 'Telepon belum diatur',
                'email' => $profilPpid->email ?? 'Email belum diatur',
                'service_hours_weekday' => '08:00 - 16:00 WITA',
                'service_hours_friday' => '08:00 - 11:30 WITA',
                'service_hours_weekend' => 'Tutup',
            ];
        });
        // --- END of Contact Info Logic ---

        $api_url = 'https://humas.sinjaikab.go.id/v1/rss-widget/index.php';
        $rss_items = Cache::remember('rss_humas_items', 1800, function () use ($api_url) {
            $items = [];
            try {
                $response = Http::get($api_url);
                if ($response->successful()) {
                    $data = $response->json();
                    if (is_array($data)) {
                        foreach (array_slice($data, 0, 16) as $item) {
                            $items[] = [
                                'title' => $item['title'] ?? '',
                                'link' => $item['link'] ?? '#',
                                'pubDate' => $item['pubDate'] ?? '',
                                'description' => $item['description'] ?? '',
                                'image' => $item['thumbnail'] ?? '',
                            ];
                        }
                    }
                }
            } catch (\Exception $e) {
                \Illuminate\Support\Facades\Log::error('Error fetching or parsing JSON feed: ' . $e->getMessage());
            }
            return $items;
        });

        $globalSliderTransitionDuration = Cache::remember('setting_slider_duration', 86400, function () {
            return Setting::where('key', 'slider_transition_duration_ms')->first();
        });
        $transitionDuration = $globalSliderTransitionDuration ? (int)$globalSliderTransitionDuration->value : 5000;

        $sliderAspectRatio = Cache::remember('setting_slider_aspect_ratio', 86400, function () {
            return Setting::where('key', 'slider_aspect_ratio')->first()->value ?? 'aspect-video';
        });
        $sliderAnimationType = Cache::remember('setting_slider_animation', 86400, function () {
            return Setting::where('key', 'slider_animation_type')->first()->value ?? 'slide';
        });

        // --- START of Laporan Kinerja Logic ---
        // Caching performance metrics for 1 hour
        $performanceMetrics = Cache::remember('home_performance_metrics', 3600, function () {
            $allPermohonans = \App\Models\PermohonanInformasi::all();
            $totalPermohonans = $allPermohonans->count();

            $totalRatings = \App\Models\PermohonanInformasi::whereNotNull('rating')->count();
            $averageRating = \App\Models\PermohonanInformasi::whereNotNull('rating')->avg('rating');
            $tingkatKepuasan = $averageRating !== null ? round(($averageRating / 5) * 100) : 0; 

            $completedPermohonans = $allPermohonans->where('status_permohonan', 'selesai');
            $totalResponseTime = 0;
            $completedCount = $completedPermohonans->count();

            foreach ($completedPermohonans as $permohonan) {
                $createdAt = \Carbon\Carbon::parse($permohonan->created_at);
                $updatedAt = \Carbon\Carbon::parse($permohonan->updated_at);
                $diff = $updatedAt->diffInDays($createdAt);
                $totalResponseTime += max(1, $diff);
            }
            $rataRataWaktuRespon = $completedCount > 0 ? round($totalResponseTime / $completedCount) : 0;
            if ($rataRataWaktuRespon === 0 && $completedCount > 0) {
                $rataRataWaktuRespon = 1;
            }

            $tingkatPenyelesaian = $totalPermohonans > 0 ? round(($completedCount / $totalPermohonans) * 100) : 0;

            return compact('tingkatKepuasan', 'rataRataWaktuRespon', 'tingkatPenyelesaian');
        });

        $tingkatKepuasan = $performanceMetrics['tingkatKepuasan'];
        $rataRataWaktuRespon = $performanceMetrics['rataRataWaktuRespon'];
        $tingkatPenyelesaian = $performanceMetrics['tingkatPenyelesaian'];

        $latestRatings = Cache::remember('home_latest_ratings', 1800, function () {
            return \App\Models\PermohonanInformasi::whereNotNull('rating')
                ->with(['user', 'responses' => function($query) {
                    $query->orderBy('created_at', 'desc');
                }])
                ->orderBy('updated_at', 'desc')
                ->take(10)
                ->get()
                ->map(function($permohonan) {
                    $ratingComment = $permohonan->responses
                        ->where('user_id', $permohonan->user_id)
                        ->first();
                    
                    $permohonan->rating_comment = $ratingComment ? $ratingComment->message : 'Memberikan penilaian tanpa komentar.';
                    return $permohonan;
                });
        });

        $ratedPermohonans = $latestRatings->take(3);
        // --- END of Laporan Kinerja Logic ---

        $latestInformasis = Cache::remember('informasi_latest_home', 3600, function () {
            return Informasi::with(['user', 'organization'])->latest()->take(16)->get();
        });

        $unitMap = collect($this->getUnitData());

        return view('frontend.home', compact('sliders', 'berita', 'galeri', 'frontendStats', 'rss_items', 'contactInfo', 'transitionDuration', 'tingkatKepuasan', 'rataRataWaktuRespon', 'tingkatPenyelesaian', 'latestInformasis', 'unitMap', 'sliderAspectRatio', 'sliderAnimationType', 'ratedPermohonans', 'latestRatings'));
    }

    public function allGaleri()
    {
        $galeri = Galeri::orderBy('is_pinned', 'desc')->orderBy('created_at', 'desc')->paginate(12); // Fetch all galleries, paginated
        
        $breadcrumbs = [
            ['title' => 'Beranda', 'url' => route('home'), 'icon' => 'fas fa-home'],
            ['title' => 'Galeri', 'url' => '#', 'icon' => 'fas fa-images'],
        ];

        return view('frontend.galeri.all', compact('galeri', 'breadcrumbs'));
    }

    public function showGaleri($hash)
    {
        $id = GeneralHelper::decodeId($hash);
        $galeri = Galeri::findOrFail($id);

        $breadcrumbs = [
            ['title' => 'Beranda', 'url' => route('home'), 'icon' => 'fas fa-home'],
            ['title' => 'Galeri', 'url' => route('frontend.galeri.all'), 'icon' => 'fas fa-images'],
            ['title' => $galeri->title, 'url' => '#', 'icon' => 'fas fa-image'],
        ];

        return view('frontend.galeri.show', compact('galeri', 'breadcrumbs'));
    }
    
    // ... (rest of the controller methods remain the same)
    
    public function debugUser()
    {
        $user = Auth::user();
        return view('debug.user', compact('user'));
    }

    public function showByCategory($category)
    {
        // ... (existing code)
    }

    public function informasiByCategory(Request $request, $category)
    {
        $pageTitle = 'Informasi ' . ucwords(str_replace('-', ' ', $category));
        
        // Gunakan pencocokan kategori yang lebih fleksibel (Informasi Berkala / Berkala)
        $query = Informasi::query()->where(function($q) use ($pageTitle) {
            $cleanTitle = str_replace('Informasi ', '', $pageTitle);
            $q->where('category', $pageTitle)
              ->orWhere('category', $cleanTitle)
              ->orWhere('category', 'like', '%' . $cleanTitle . '%');
        });

        // FILTER UNIT ADMIN (Default Active if filter_unit=1)
        if ($request->get('filter_unit', 1) == 1 && Auth::check() && !Auth::user()->isSuperAdmin()) {
            $userUnitId = Auth::user()->unit_id;
            if ($userUnitId) {
                $query->where('unit_id', $userUnitId);
            }
        }

        $unitMap = $this->getUnitData(); 

        // Check for status filter first
        $searchTerm = $request->input('search');
        $isStatusFilter = false;
        if ($searchTerm) {
            $lowerSearchTerm = strtolower(trim($searchTerm));
            // Hanya filter status jika diminta secara eksplisit lewat pencarian
            if ($lowerSearchTerm === 'berlaku') {
                $query->whereIn('status', ['BERLAKU', 'aktif', 'AKTIF']);
                $isStatusFilter = true;
            } elseif ($lowerSearchTerm === 'arsip') {
                $query->where('status', 'ARSIP');
                $isStatusFilter = true;
            }
        }

        // Apply title/description search filter only if it's not a strict status filter
        if ($request->has('search') && $request->search != '' && !$isStatusFilter) {
            $searchTerm = trim($request->search);
            
            // Pecah kata kunci menjadi array
            $words = array_filter(explode(' ', $searchTerm), function($w) {
                return strlen($w) > 1;
            });

            $matchingUnitIds = [];
            foreach ($unitMap as $unitId => $unit) {
                if (stripos($unit['unit_nama'], $searchTerm) !== false) {
                    $matchingUnitIds[] = $unitId;
                }
            }

            $query->where(function($q) use ($searchTerm, $words, $matchingUnitIds) {
                $q->where('title', 'like', '%' . $searchTerm . '%')
                  ->orWhere('deskripsi', 'like', '%' . $searchTerm . '%');

                if (!empty($words)) {
                    foreach ($words as $word) {
                        $q->orWhere('title', 'like', '%' . $word . '%');
                    }
                }

                if (!empty($matchingUnitIds)) {
                    $q->orWhereIn('unit_id', $matchingUnitIds);
                }
            });

            // RELEVANCY RANKING
            $scoreSql = "CASE 
                WHEN title = " . DB::getPdo()->quote($searchTerm) . " THEN 100 
                WHEN title LIKE " . DB::getPdo()->quote($searchTerm . '%') . " THEN 50 
                WHEN title LIKE " . DB::getPdo()->quote('%' . $searchTerm . '%') . " THEN 30 ";
            
            if (!empty($words)) {
                foreach ($words as $word) {
                    $scoreSql .= " WHEN title LIKE " . DB::getPdo()->quote('%' . $word . '%') . " THEN 10 ";
                }
            }
            $scoreSql .= " ELSE 0 END";

            $query->orderByRaw("($scoreSql) DESC");
        }

        // Apply date filters
        if ($request->has('date_from') && $request->date_from != '') {
            $query->whereDate('tanggal_upload', '>=', $request->date_from);
        }
        if ($request->has('date_to') && $request->date_to != '') {
            $query->whereDate('tanggal_upload', '<=', $request->date_to);
        }
        
        // Apply sorting
        if ($request->get('sort_created', 1) == 1) {
            // Urutkan berdasarkan waktu upload/edit terbaru (created_at)
            $query->orderBy('created_at', 'desc');
        } else {
            $sort = $request->get('sort', 'tanggal_upload_desc');
            switch ($sort) {
                case 'title_asc':
                    $query->orderBy('title', 'asc');
                    break;
                case 'title_desc':
                    $query->orderBy('title', 'desc');
                    break;
                case 'tanggal_upload_asc':
                    $query->orderBy('tanggal_upload', 'asc');
                    break;
                case 'tanggal_upload_desc':
                    $query->orderBy('tanggal_upload', 'desc');
                    break;
                default:
                    $query->orderBy('tanggal_upload', 'desc');
                    break;
            }
        }

        $perPage = $request->get('per_page', 10);
        $informasis = $query->paginate($perPage);
        
        $unitData = $this->getUnitData();
        $unitMap = collect($unitData); // Ensure it's a Collection

        $breadcrumbs = [
            ['title' => 'Beranda', 'url' => route('home'), 'icon' => 'fas fa-home'],
        ];

        // Dynamically get icon from menu config
        $menuConfig = config('menu');
        $categoryIcon = 'fas fa-folder-open'; // Default icon
        foreach ($menuConfig as $menuItem) {
            if (isset($menuItem['children'])) {
                foreach ($menuItem['children'] as $childItem) {
                    if (isset($childItem['title']) && $childItem['title'] === $pageTitle) {
                        $categoryIcon = 'fas fa-' . $childItem['icon'];
                        break 2; // Break from both loops
                    }
                }
            }
        }
        $breadcrumbs[] = ['title' => $pageTitle, 'url' => '', 'icon' => $categoryIcon];

        return view('frontend.informasi.category', compact('informasis', 'pageTitle', 'unitMap', 'breadcrumbs'));
    }
    
    private function getUnitData()
    {
        return GeneralHelper::getUnitData();
    }

    public function show(Informasi $informasi)
    {
        // ... (existing code)
    }

    public function detailBySlug($slug)
    {
        $informasi = Cache::remember('informasi_detail_slug_' . $slug, 3600, function () use ($slug) {
            return Informasi::with(['official.position', 'organization'])->where('slug', $slug)->firstOrFail();
        });
        
        // 1. If this is an official profile, redirect directly to the official's profile page
        if ($informasi->official) {
            $official = $informasi->official;
            $positionSlug = $official->position->slug ?? '';

            switch ($positionSlug) {
                case 'bupati-sinjai':
                    return redirect()->route('official.bupati');
                case 'wakil-bupati-sinjai':
                    return redirect()->route('official.wakil-bupati');
                case 'sekretaris-daerah-sinjai':
                    return redirect()->route('official.sekretaris-daerah');
                default:
                    return redirect()->route('official.profile.show', $official->slug);
            }
        }

        // 2. If this is an organization profile (Struktur Organisasi), redirect to the OPD detail page
        if (strpos($informasi->content, 'struktur_organisasi_') === 0) {
            $orgId = str_replace('struktur_organisasi_', '', $informasi->content);
            $organization = \App\Models\Organization::find($orgId);
            if ($organization) {
                return redirect()->route('opd.detail', $organization->slug);
            }
        }

        $informasi->increment('views_count');

        $unitName = '-';
        if ($informasi->unit_id) {
            $unitId = trim((string)$informasi->unit_id);
            $allUnits = $this->getUnitData();
            $unit = $allUnits->get($unitId);
            $unitName = $unit['unit_nama'] ?? 'Unit Kerja Tidak Terdaftar';
        } elseif ($informasi->user && $informasi->user->opd_name) {
            $unitName = $informasi->user->opd_name;
        }
        
        $officialProfileUrl = null;
        // (Removing previous logic here as it's now handled by the redirect above)

        $previousParams = session('previous_informasi_params');

        $uploaderName = 'Tidak Diketahui';
        if ($informasi->user) {
            $user = $informasi->user;
            if ($user->isSuperAdmin()) {
                // If it's a superadmin and they uploaded to a different unit, show "Admin PPID [Unit Name]"
                if ($informasi->unit_id && (string)$informasi->unit_id !== (string)$user->unit_id) {
                    $uploaderName = 'Admin PPID ' . $unitName;
                } else {
                    $uploaderName = $user->name;
                }
            } else {
                // For regular admins, just show their name
                $uploaderName = $user->name;
            }
        } else {
            // Fallback for records where user_id is NULL (likely uploaded by superadmin before fix)
            $uploaderName = 'Admin PPID ' . $unitName;
        }

        // Ambil Informasi Terkait (Unit dan Kategori yang sama)
        $relatedInformasis = Informasi::where('category', $informasi->category)
            ->where('unit_id', $informasi->unit_id)
            ->where('id', '!=', $informasi->id)
            ->whereIn('status', ['BERLAKU', 'aktif'])
            ->latest()
            ->take(6)
            ->get();

        return view('frontend.informasi.detail', compact('informasi', 'unitName', 'previousParams', 'officialProfileUrl', 'uploaderName', 'relatedInformasis'));
    }

    public function download($id)
    {
        $informasi = Informasi::findOrFail($id);

        if ($informasi->file && Storage::disk('public')->exists($informasi->file)) {
            $informasi->increment('download_count');
            return Storage::disk('public')->download($informasi->file);
        }

        abort(404, 'File not found.');
    }

    public function visitUrl($id)
    {
        $informasi = Informasi::findOrFail($id);

        $url = $informasi->url;

        // Validasi URL: hanya izinkan skema http dan https untuk mencegah Open Redirect
        if (
            !$url ||
            !filter_var($url, FILTER_VALIDATE_URL) ||
            !in_array(strtolower(parse_url($url, PHP_URL_SCHEME)), ['http', 'https'])
        ) {
            abort(400, 'Tautan tidak valid atau tidak dapat dibuka.');
        }

        $informasi->increment('download_count');

        return redirect()->away($url);
    }

    public function page($page, $subpage = null)
    {
        $viewName = "frontend.pages.{$page}";
        if ($subpage) {
            $viewName .= ".{$subpage}";
        }

        if (view()->exists($viewName)) {
            $data = [];
            
            // Logic specific for 'laporan/survei'
            if ($page === 'laporan' && $subpage === 'survei') {
                $surveys = \App\Models\Survey::whereIn('type', ['default', 'skm', 'ppid'])
                                    ->where('status', 'Aktif')
                                    ->latest()
                                    ->get();
                $data['surveys'] = $surveys;
                // Keep defaultSurvey for backward compatibility if needed, but we'll use surveys in the view
                $data['defaultSurvey'] = $surveys->where('type', 'default')->first();
            }

            // Logic specific for 'laporan/ppid'
            if ($page === 'laporan' && $subpage === 'ppid') {
                $laporans = \App\Models\Laporan::where('type', 'tahunan')
                                    ->where('published', true)
                                    ->orderBy('tahun', 'desc')
                                    ->latest()
                                    ->get();
                $data['laporans'] = $laporans;
            }

            return view($viewName, $data);
        }

        abort(404);
    }
    
    private function getPositionsTree($organizationId, $parentId = null)
    {
        // ... (existing code)
    }
    
    private function countMembersInSubtree($position, &$organization)
    {
        // ... (existing code)
    }
    
    private function countMembersInTree($positions)
    {
        // ... (existing code)
    }
    
    private function generateOrganizationalChartSvg($positions, $orgName)
    {
        // ... (existing code)
    }
    
    private function calculateLayout($positions)
    {
        // ... (existing code)
    }
    
    private function organizeByLevel($positions, &$result, $level)
    {
        // ... (existing code)
    }
    
    public function organizationDetail(\App\Models\Organization $organization)
    {
        // ... (existing code)
    }
    
    private function buildChartNodesForOrganization($positions, $orgId, $parentId = null)
    {
        // ... (existing code)
    }

    public function opdList()
    {
        $organizations = \App\Models\Organization::with('strukturOrganisasi.informasi')->get();
        $user = auth()->user();
        $api_unit_id = null;

        if ($user && $user->nip) {
            $apiData = \App\Models\User::getDataFromApi($user->nip);
            if (isset($apiData['unit_id'])) {
                $api_unit_id = $apiData['unit_id'];
            }
        }

        // Fetch unit data from API
        $unitData = collect($this->getUnitData());

        // Group Organizations based on new requirements
        $groupedOrganizations = [
            'OPD' => [],
            'Kecamatan' => [],
            'Wilayah (Desa & Kelurahan)' => []
        ];

        $organizations->each(function ($organization) use ($unitData, &$groupedOrganizations) {
            // 1. Abaikan kartu Pemerintah Kabupaten/Daerah
            if (
                (string) $organization->remote_id === '7307'
                || stripos($organization->name, 'PEMERINTAH DAERAH') !== false
                || strcasecmp(trim($organization->name), 'Pemerintah Kabupaten Sinjai') === 0
            ) {
                return;
            }

            $name = $organization->name;
            $matchingUnit = $unitData->get($organization->remote_id);
            $organization->api_address = $matchingUnit['unit_alamat'] ?? 'Alamat belum ditambahkan';
            $kecamatanName = $matchingUnit['kecamatan'] ?? null;

            if (stripos($name, 'Dinas') !== false || stripos($name, 'Badan') !== false) {
                $groupedOrganizations['OPD'][] = $organization;
            } elseif (stripos($name, 'Kecamatan') !== false) {
                $groupedOrganizations['Kecamatan'][] = $organization;
            } elseif (stripos($name, 'Desa') !== false || stripos($name, 'Kelurahan') !== false) {
                $kecKey = $kecamatanName ?? 'Lainnya';
                if (!isset($groupedOrganizations['Wilayah (Desa & Kelurahan)'][$kecKey])) {
                    $groupedOrganizations['Wilayah (Desa & Kelurahan)'][$kecKey] = [];
                }
                $groupedOrganizations['Wilayah (Desa & Kelurahan)'][$kecKey][] = $organization;
            } else {
                // Lembaga Lainnya masuk ke OPD
                $groupedOrganizations['OPD'][] = $organization;
            }
        });

        // Urutkan Wilayah berdasarkan Nama Kecamatan
        if (!empty($groupedOrganizations['Wilayah (Desa & Kelurahan)'])) {
            ksort($groupedOrganizations['Wilayah (Desa & Kelurahan)']);
        }

        $groupedOrganizations = array_filter($groupedOrganizations, fn($group) => count($group) > 0);

        return view('frontend.opd.list', compact('groupedOrganizations', 'user', 'api_unit_id'));
    }

    public function unitLokalList()
    {
        $organizations = \App\Models\Organization::with('strukturOrganisasi.informasi')->get();
        $user = auth()->user();
        $api_unit_id = null;

        if ($user && $user->nip) {
            $apiData = \App\Models\User::getDataFromApi($user->nip);
            if (isset($apiData['unit_id'])) {
                $api_unit_id = $apiData['unit_id'];
            }
        }

        $unitData = collect($this->getUnitData());

        $groupedOrganizations = [
            'Wilayah Kelurahan' => [],
            'Wilayah Desa' => []
        ];

        $organizations->each(function ($organization) use ($unitData, &$groupedOrganizations) {
            if (stripos($organization->name, 'Kelurahan') !== false) {
                $groupedOrganizations['Wilayah Kelurahan'][] = $organization;
            } elseif (stripos($organization->name, 'Desa') !== false) {
                $groupedOrganizations['Wilayah Desa'][] = $organization;
            }

            $matchingUnit = $unitData->get($organization->remote_id);
            $organization->api_address = $matchingUnit['unit_alamat'] ?? 'Alamat belum ditambahkan';
        });

        $groupedOrganizations = array_filter($groupedOrganizations, fn($group) => count($group) > 0);

        return view('frontend.opd.list-lokal', compact('groupedOrganizations', 'user', 'api_unit_id'));
    }
    public function opdDetail(\App\Models\Organization $organization)
    {
        $informasi = Informasi::where('content', 'struktur_organisasi_' . $organization->id)->first();
        return view('frontend.opd.detail', compact('organization', 'informasi'));
    }

    /**
     * Show the form for managing the organizational structure from the frontend.
     *
     * @param  \App\Models\Organization  $organization
     * @return \Illuminate\Http\Response
     */
    public function manageStrukturOrganisasiPublic(\App\Models\Organization $organization)
    {
        $user = Auth::user();
        if (!$user) {
            abort(403, 'Anda harus login untuk mengakses halaman ini.');
        }

        $hasAccess = false;

        // Cek akses Super Admin
        if ($user->isSuperAdmin()) {
            $hasAccess = true;
        }

        // 1. Cek unit_id lokal user
        if (!$hasAccess && $user->unit_id && (string)$user->unit_id === (string)$organization->remote_id) {
            $hasAccess = true;
        }

        // 2. Cek unit_id dari API (fallback jika lokal tidak cocok atau kosong)
        if (!$hasAccess && $user->nip) {
            $apiData = \App\Models\User::getDataFromApi($user->nip);
            $api_unit_id = $apiData['unit_id'] ?? null;
            
            if (!is_null($api_unit_id) && (string)$api_unit_id === (string)$organization->remote_id) {
                $hasAccess = true;
            }
        }

        if (!$hasAccess) {
            abort(403, 'Anda tidak memiliki akses untuk mengelola profil OPD ini. Akses hanya diberikan sesuai dengan unit kerja yang terdaftar pada NIP Anda.');
        }

        $struktur = \App\Models\StrukturOrganisasi::firstOrCreate(
            ['organization_id' => $organization->id],
            ['title' => 'Struktur ' . $organization->name]
        );

        return view('frontend.opd.manage-public', compact('organization', 'struktur'));
    }


    /**
     * Update the organizational structure details from the frontend.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \App\Models\Organization  $organization
     * @return \Illuminate\Http\Response
     */
    public function updateStrukturOrganisasiPublic(Request $request, \App\Models\Organization $organization)
    {
        $user = Auth::user();
        if (!$user) {
            abort(403, 'Anda harus login untuk mengakses halaman ini.');
        }

        $hasAccess = false;

        // Cek akses Super Admin
        if ($user->isSuperAdmin()) {
            $hasAccess = true;
        }

        // 1. Cek unit_id lokal
        if (!$hasAccess && $user->unit_id && (string)$user->unit_id === (string)$organization->remote_id) {
            $hasAccess = true;
        }

        // 2. Cek unit_id dari API
        if (!$hasAccess && $user->nip) {
            $apiData = \App\Models\User::getDataFromApi($user->nip);
            $api_unit_id = $apiData['unit_id'] ?? null;
            
            if (!is_null($api_unit_id) && (string)$api_unit_id === (string)$organization->remote_id) {
                $hasAccess = true;
            }
        }

        if (!$hasAccess) {
            abort(403, 'Anda tidak memiliki akses untuk mengelola profil OPD ini.');
        }

        $request->validate([
            'structure_image' => 'nullable|image|mimes:jpeg,png,jpg,gif,svg|max:10240', // 10 MB
            'website_url' => 'nullable|url',
        ]);

        $struktur = \App\Models\StrukturOrganisasi::firstOrCreate(
            ['organization_id' => $organization->id]
        );

        if ($request->hasFile('structure_image')) {
            $path = $this->processImage($request->file('structure_image'), 'struktur_organisasi');
            if ($struktur->image_path) {
                Storage::disk('public')->delete($struktur->image_path);
            }
            $struktur->image_path = $path;
        }
        
        $struktur->title = 'Struktur ' . $organization->name;
        $struktur->save();

        // Save the website_url to the organization
        $organization->website_url = $request->website_url;
        $organization->save(); // Save the organization model

        // Now, update or create the corresponding Informasi record
        $informasi = Informasi::firstOrNew(
            ['content' => 'struktur_organisasi_' . $organization->id]
        );

        // Update always to ensure consistency and visibility in "Informasi Berkala"
        $informasi->title = 'Profil ' . $organization->name;
        $informasi->deskripsi = 'Informasi mengenai profil ' . $organization->name . ', termasuk struktur organisasi dan tautan situs web.';
        $informasi->status = 'aktif';
        $informasi->category = 'Informasi Berkala';
        $informasi->jenis_dokumen = 'Profil Badan Publik';
        $informasi->user_id = Auth::id();
        $informasi->unit_id = $organization->unit_id; // Gunakan unit_id organisasi
        $informasi->tahun = $informasi->tahun ?? now()->year;
        $informasi->tanggal_upload = $informasi->tanggal_upload ?? now()->toDateString();

        // Update URL and image path if they exist
        $informasi->url = $request->website_url;
        if ($struktur->image_path) {
            $informasi->file = $struktur->image_path;
        }
        
        $informasi->save();

        return redirect()->back()->with('success', 'Struktur organisasi berhasil diperbarui.');
    }

    /**
     * Process the uploaded image: convert to WebP and save.
     *
     * @param \Illuminate\Http\UploadedFile $file
     * @param string $directory
     * @return string The path to the saved image.
     */
    private function processImage($file, $directory)
    {
        $imageManager = new ImageManager(new Driver());
        $image = $imageManager->read($file->path());

        // Encode the image to WebP format with 80% quality
        $encodedImage = $image->toWebp(80);

        $fileName = pathinfo(str_replace(' ', '_', $file->getClientOriginalName()), PATHINFO_FILENAME) . '_' . time() . '.webp';
        $path = $directory . '/' . $fileName;

        Storage::disk('public')->put($path, (string) $encodedImage);

        return $path;
    }

    public function submitContactForm(Request $request)
    {
        try {
            $validatedData = $request->validate([
                'name' => 'required|string|max:255',
                'email' => 'required|email|max:255',
                'subject' => 'required|string|max:255',
                'message' => 'required|string',
            ]);

            // For now, just log the data. In a real application, you'd store this
            // in a database, send an email, or use a notification system.
            \Illuminate\Support\Facades\Log::info('New contact form submission:', $validatedData);

            return response()->json(['message' => 'Pesan berhasil dikirim!'], 200);

        } catch (ValidationException $e) {
            return response()->json([
                'message' => 'Terdapat kesalahan dalam pengisian form.',
                'errors' => $e->errors()
            ], 422);
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error('Error submitting contact form: ' . $e->getMessage());
            return response()->json(['message' => 'Terjadi kesalahan pada server. Silakan coba lagi.'], 500);
        }
    }

    public function laporanPpid()
    {
        // Get all published reports, sorted by year descending
        $laporans = \App\Models\Laporan::where('published', true)
                                    ->orderBy('tahun', 'desc')
                                    ->get()
                                    ->map(function($laporan) {
                                        $laporan->encoded_id = strtoupper(base_convert(($laporan->id + 100000000) * 7, 10, 36));
                                        return $laporan;
                                    });

        $breadcrumbs = [
            ['title' => 'Beranda', 'url' => route('home'), 'icon' => 'fas fa-home'],
            ['title' => 'Laporan PPID', 'url' => '#', 'icon' => 'fas fa-file-alt'],
        ];

        return view('frontend.pages.laporan.ppid', compact('laporans', 'breadcrumbs'));
    }

    public function previewLaporan($token)
    {
        try {
            $id = (base_convert(strtolower($token), 36, 10) / 7) - 100000000;
            $laporan = \App\Models\Laporan::findOrFail($id);
            return view('frontend.pages.laporan.preview', compact('laporan', 'token'));
        } catch (\Exception $e) {
            abort(404);
        }
    }

    public function serveLaporanFile($token)
    {
        try {
            $id = (base_convert(strtolower($token), 36, 10) / 7) - 100000000;
            $laporan = \App\Models\Laporan::findOrFail($id);
            
            $disk = \Illuminate\Support\Facades\Storage::disk('public');

            if (!$laporan->file || !$disk->exists($laporan->file)) {
                abort(404, 'File not found');
            }

            $path = $disk->path($laporan->file);

            return response()->file($path, [
                'Content-Type' => 'application/octet-stream',
            ]);
        } catch (\Exception $e) {
            abort(404);
        }
    }
    /**
     * Display the active Profil PPID on the frontend.
     */
    public function showProfilPpid()
    {
        $profilPpid = \App\Models\ProfilPpid::where('status', true)->first();

        // If no active profile found, you might want to show a 404 page or a default message
        if (!$profilPpid) {
            abort(404, 'Profil PPID aktif tidak ditemukan.');
        }

        return view('frontend.profil.show', compact('profilPpid'));
    }

    public function editPimpinanPublic(Official $official)
    {
        $user = Auth::user();
        if (!$user) {
            abort(403, 'Anda harus login untuk mengakses halaman ini.');
        }

        $hasAccess = false;

        // 1. Superadmin selalu punya akses
        if ($user->isSuperAdmin()) {
            $hasAccess = true;
        }

        // 2. Cek Unit ID Lokal
        if (!$hasAccess && $user->unit_id && isset($official->organization) && (string)$user->unit_id === (string)$official->organization->remote_id) {
            $hasAccess = true;
        }

        // 3. Cek Unit ID dari API (Fallback)
        if (!$hasAccess && $user->nip) {
            $apiData = \App\Models\User::getDataFromApi($user->nip);
            $api_unit_id = $apiData['unit_id'] ?? null;
            if (!is_null($api_unit_id) && isset($official->organization) && (string)$api_unit_id === (string)$official->organization->remote_id) {
                $hasAccess = true;
            }
        }
        
        if (!$hasAccess) {
            abort(403, 'Anda tidak memiliki akses untuk mengelola pimpinan ini. Akses hanya diberikan kepada Superadmin atau Admin Unit Kerja yang bersangkutan.');
        }

        $positions = \App\Models\Position::orderBy('name')->get();
        $organizations = \App\Models\Organization::orderBy('name')->get();

        return view('frontend.profil.edit-pimpinan', compact('official', 'positions', 'organizations'));
    }


    public function updatePimpinanPublic(Request $request, Official $official)
    {
        $user = Auth::user();
        if (!$user) {
            abort(403, 'Anda harus login untuk mengakses halaman ini.');
        }

        $hasAccess = false;

        // 1. Superadmin
        if ($user->isSuperAdmin()) {
            $hasAccess = true;
        }

        // 2. Cek Unit ID Lokal
        if (!$hasAccess && $user->unit_id && isset($official->organization) && (string)$user->unit_id === (string)$official->organization->remote_id) {
            $hasAccess = true;
        }

        // 3. Cek Unit ID dari API
        if (!$hasAccess && $user->nip) {
            $apiData = \App\Models\User::getDataFromApi($user->nip);
            $api_unit_id = $apiData['unit_id'] ?? null;
            if (!is_null($api_unit_id) && isset($official->organization) && (string)$api_unit_id === (string)$official->organization->remote_id) {
                $hasAccess = true;
            }
        }
        
        if (!$hasAccess) {
            abort(403, 'Anda tidak memiliki akses untuk mengelola pimpinan ini.');
        }

        $request->validate([
            'full_name' => 'required|string|max:255',
            'jenis_kelamin' => 'nullable|string|in:Laki-laki,Perempuan',
            'birth_place' => 'nullable|string|max:255',
            'birth_date' => 'nullable|date',
            'religion' => 'nullable|string|max:255',
            'nip' => 'nullable|string|max:255',
            'biography' => 'nullable|string',
            'photo' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:2048',
            'start_term' => 'nullable|date',
            'end_term' => 'nullable|date|after_or_equal:start_term',
            'status' => 'required|in:active,inactive,draft',
            'marital_status' => 'nullable|string|max:255',
            'occupation' => 'nullable|string|max:255',
            'email' => 'nullable|email|max:255',
            'home_address' => 'nullable|string',
            'spouse_name' => 'nullable|string|max:255',
            'status_jabatan' => 'nullable|string|max:255',
        ]);

        \Log::info('Updating Official ID: ' . $official->id, $request->except(['photo']));

        DB::transaction(function () use ($request, $official) {
            $photoPath = $official->photo;
            if ($request->hasFile('photo')) {
                if ($official->photo) {
                    Storage::disk('public')->delete($official->photo);
                }
                $photoPath = $request->file('photo')->store('officials', 'public');
            }

            $baseSlug = Str::slug($request->full_name);
            $slug = $baseSlug;
            $counter = 1;
            while (Official::where('slug', $slug)->where('id', '!=', $official->id)->exists()) {
                $slug = $baseSlug . '-' . $counter;
                $counter++;
            }

            // Logika Kunci Jabatan Otomatis
            $positionId = $official->position_id;
            if ($official->position && in_array($official->position->slug, ['kepala-opd', 'kepala-desa', 'lurah'])) {
                $orgNameLower = strtolower($official->organization->name ?? '');
                $targetSlug = 'kepala-opd';
                
                if (str_contains($orgNameLower, 'desa')) {
                    $targetSlug = 'kepala-desa';
                } elseif (str_contains($orgNameLower, 'kelurahan')) {
                    $targetSlug = 'lurah';
                }
                
                $targetPosition = \App\Models\Position::where('slug', $targetSlug)->first();
                if ($targetPosition) {
                    $positionId = $targetPosition->id;
                }
            }

            $official->update([
                'full_name' => $request->full_name,
                'position_id' => $positionId,
                'jenis_kelamin' => $request->jenis_kelamin,
                'birth_place' => $request->birth_place,
                'birth_date' => $request->birth_date,
                'religion' => $request->religion,
                'nip' => $request->nip,
                'biography' => $request->biography,
                'photo' => $photoPath,
                'start_term' => $request->start_term,
                'end_term' => $request->end_term,
                'status' => $request->status,
                'slug' => $slug,
                'marital_status' => $request->marital_status,
                'occupation' => $request->occupation,
                'email' => $request->email,
                'home_address' => $request->home_address,
                'spouse_name' => $request->spouse_name,
                'status_jabatan' => $request->status_jabatan,
            ]);

            // Simplified update for related models: delete and recreate
            $official->careerHistories()->delete();
            if ($request->has('career_histories') && is_array($request->career_histories)) {
                foreach ($request->career_histories as $careerData) {
                    if (!empty($careerData['title'])) {
                        $official->careerHistories()->create([
                            'title' => $careerData['title'],
                            'organization_name' => $careerData['organization_name'] ?? '',
                            'start_year' => $careerData['start_year'] ?? null,
                            'end_year' => $careerData['end_year'] ?? null,
                            'description' => $careerData['description'] ?? null,
                        ]);
                    }
                }
            }

            $official->educations()->delete();
            if ($request->has('educations') && is_array($request->educations)) {
                foreach ($request->educations as $educationData) {
                    if (!empty($educationData['degree'])) {
                        $official->educations()->create([
                            'degree' => $educationData['degree'],
                            'institution' => $educationData['institution'] ?? '',
                            'start_year' => $educationData['start_year'] ?? null,
                            'end_year' => $educationData['end_year'] ?? null,
                        ]);
                    }
                }
            }

            $official->awards()->delete();
            if ($request->has('awards') && is_array($request->awards)) {
                foreach ($request->awards as $awardData) {
                    if (!empty($awardData['title'])) {
                        $official->awards()->create([
                            'title' => $awardData['title'],
                            'issuer' => $awardData['issuer'] ?? '',
                            'year' => $awardData['year'] ?? null,
                            'description' => $awardData['description'] ?? null,
                        ]);
                    }
                }
            }
            
            $official->children()->delete();
            if ($request->has('children') && is_array($request->children)) {
                foreach ($request->children as $childData) {
                    if (!empty($childData['name'])) {
                        $official->children()->create([
                            'name' => $childData['name'],
                            'birth_place' => $childData['birth_place'] ?? null,
                            'birth_date' => $childData['birth_date'] ?? null,
                        ]);
                    }
                }
            }

            $official->trainingHistories()->delete();
            if ($request->has('training_histories') && is_array($request->training_histories)) {
                foreach ($request->training_histories as $trainingData) {
                    if (!empty($trainingData['name'])) {
                        $official->trainingHistories()->create([
                            'name' => $trainingData['name'],
                            'year' => $trainingData['year'] ?? null,
                            'organizer' => $trainingData['organizer'] ?? null,
                        ]);
                    }
                }
            }

            $official->organizationalHistories()->delete();
            if ($request->has('organizational_histories') && is_array($request->organizational_histories)) {
                foreach ($request->organizational_histories as $orgData) {
                    if (!empty($orgData['organization_name'])) {
                        $official->organizationalHistories()->create([
                            'organization_name' => $orgData['organization_name'],
                            'position' => $orgData['position'] ?? '',
                            'start_year' => $orgData['start_year'] ?? null,
                            'end_year' => $orgData['end_year'] ?? null,
                        ]);
                    }
                }
            }

            // Update corresponding Informasi record
            $informasi = Informasi::firstOrNew(['official_id' => $official->id]);
            
            $organizationName = $official->organization->name ?? '';
            $positionName = $official->position ? $official->position->name : 'Pimpinan';

            $dynamicTitle = 'Profil Pimpinan ' . $positionName . ' ' . $organizationName;
            
            // Clean up title (remove double spaces or redundant "Kepala" if necessary)
            $dynamicTitle = preg_replace('/\s+/', ' ', $dynamicTitle);

            $informasi->title = $dynamicTitle;
            $informasi->deskripsi = 'Dokumen ini berisi data dari profil pimpinan.';
            $informasi->content = json_encode($official->load([
                'careerHistories', 'educations', 'awards', 'children', 'trainingHistories', 'organizationalHistories'
            ]));
            $informasi->status = $official->status === 'active' ? 'BERLAKU' : 'ARSIP';
            $informasi->category = 'Informasi Berkala'; // Explicitly set category
            $informasi->jenis_dokumen = 'Profil Badan Publik'; // Explicitly set jenis_dokumen
            $informasi->tahun = $official->start_term ? date('Y', strtotime($official->start_term)) : date('Y');
            $informasi->tanggal_upload = $official->start_term ?? now();
            $informasi->user_id = Auth::id();
            $informasi->unit_id = $official->organization->unit_id; // Gunakan unit_id organisasi dari official
            $informasi->save();
        });

        // Tentukan rute redirect berdasarkan jenis organisasi
        $orgName = strtolower($official->organization->name ?? '');
        if (str_contains($orgName, 'desa ') || str_contains($orgName, 'kelurahan ')) {
            return redirect()->route('official.unit-lokal')->with('success', 'Profil pimpinan berhasil diperbarui.');
        }

        return redirect()->route('official.pejabat-daerah')->with('success', 'Profil pimpinan berhasil diperbarui.');
    }

    public function search(Request $request)
    {
        $query = $request->input('q');

        if (empty($query)) {
            return redirect()->route('home');
        }

        $searchTerm = trim($query);
        $searchLower = strtolower($searchTerm);
        $words = array_filter(explode(' ', $searchTerm), function($w) {
            return strlen($w) > 1;
        });

        // Ambil data yang cukup luas agar hasil tidak terlalu kaku (fuzzy)
        $informasiQuery = Informasi::with(['user', 'organization']);
        $informasiQuery->where(function($q) use ($searchTerm, $words) {
            $q->where('title', 'like', '%' . $searchTerm . '%')
              ->orWhere('deskripsi', 'like', '%' . $searchTerm . '%');
            
            if (!empty($words)) {
                foreach ($words as $word) {
                    $q->orWhere('title', 'like', '%' . $word . '%');
                }
            }
        });

        // Ambil unitMap untuk nama dinas
        $unitMap = collect($this->getUnitData());

        // Hitung skor kemiripan secara presisi menggunakan PHP di memori
        $allResults = $informasiQuery->get()->map(function($item) use ($searchLower, $words) {
            $titleLower = strtolower($item->title);
            
            // Hitung persentase kemiripan teks (0-100)
            similar_text($titleLower, $searchLower, $percent);
            
            $score = $percent * 20; // Bobot utama dari kemiripan karakter

            // SUPER BONUS jika judul persis sama atau terkandung utuh
            if ($titleLower === $searchLower) $score += 5000;
            if (str_contains($searchLower, $titleLower) && strlen($titleLower) > 5) $score += 2000;
            if (str_contains($titleLower, $searchLower)) $score += 1000;
            
            // Bonus per kata yang cocok
            foreach ($words as $word) {
                if (str_contains($titleLower, strtolower($word))) $score += 100;
            }

            $item->search_score = $score;
            return $item;
        })->sortByDesc('search_score');

        // Logic Manual Pagination (10 item per halaman)
        $currentPage = $request->input('page', 1);
        $perPage = 10;
        $currentItems = $allResults->slice(($currentPage - 1) * $perPage, $perPage)->values();
        
        $informasiResults = new \Illuminate\Pagination\LengthAwarePaginator(
            $currentItems,
            $allResults->count(),
            $perPage,
            $currentPage,
            ['path' => $request->url(), 'query' => $request->query()]
        );

        // Standar Layanan
        $standarLayananResults = SubStandarLayanan::where('title', 'like', '%' . $searchTerm . '%');
        if (!empty($words)) {
            foreach ($words as $word) { $standarLayananResults->orWhere('title', 'like', '%' . $word . '%'); }
        }
        $standarLayananResults = $standarLayananResults->take(10)->get();

        $orgResults = \App\Models\Organization::where('name', 'like', "%{$searchTerm}%")->take(5)->get();

        $breadcrumbs = [
            ['title' => 'Beranda', 'url' => route('home'), 'icon' => 'fas fa-home'],
            ['title' => 'Pencarian', 'url' => '#', 'icon' => 'fas fa-search'],
        ];

        return view('frontend.search', compact('query', 'informasiResults', 'standarLayananResults', 'orgResults', 'breadcrumbs', 'unitMap'));
    }

    /**
     * Record a visit for today.
     */
    private function recordVisit()
    {
        $today = Carbon::today()->toDateString();

        \Log::info("Attempting to record visit for today: {$today}");

        $statistik = Statistik::firstOrCreate(
            ['nama' => $today],
            ['jumlah' => 0]
        );

        // Check if a new record was created or an existing one was found
        if ($statistik->wasRecentlyCreated) {
            \Log::info("New Statistik record created for {$today} with initial count 1.");
        } else {
            \Log::info("Existing Statistik record found for {$today}. Current count: {$statistik->jumlah}.");
        }

        $statistik->increment('jumlah');
        \Log::info("Statistik record for {$today} incremented. New count: {$statistik->jumlah}.");
    }
}
