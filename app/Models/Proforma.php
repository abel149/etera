<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

class Proforma extends Model implements HasMedia
{
    use HasFactory;
    use InteractsWithMedia;

    protected $appends = ['number_of_proformas', 'applicants_remaining', 'remaining_garages', 'remaining_shops'];

    protected $guarded = [];

    protected $attributes = [
        'license_plate_number' => '',
    ];

    protected $casts = [
        'timer_expires_at' => 'datetime',
        'decrypted_at' => 'datetime',
        'auto_selection_enabled' => 'boolean',
        'auto_selection_count' => 'integer',
        'close_request' => 'boolean',
        'insured' => 'boolean',
        'call_customer' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope('created_desc', function (Builder $query) {
            $query->orderBy('created_at', 'desc');
        });

        // Send email to 251etera@gmail.com for every new proforma
        static::created(function (Proforma $proforma) {
            try {
                $posterName = $proforma->poster?->name ?? 'Unknown';
                $posterRole = $proforma->poster?->role ?? 'Unknown';
                $brandName = $proforma->brand?->name ?? 'N/A';

                // Telegram notification to admins (if configured).
                // Deferred until after the HTTP response so the synchronous
                // api.telegram.org calls don't block proforma creation.
                dispatch(function () use ($proforma) {
                    try {
                        $telegram = new \App\Services\TelegramService();
                        $telegram->sendProformaRequestedNotificationToAdmins($proforma);
                    } catch (\Throwable $e) {
                        \Illuminate\Support\Facades\Log::warning('Failed to send proforma requested Telegram notification to admins', [
                            'proforma_id' => $proforma->id,
                            'error' => $e->getMessage(),
                        ]);
                    }
                })->afterResponse();

               /* // Send email notification for new proforma (if enabled)
                if (\App\Models\EmailSetting::isEnabled('proforma_created')) {
                    \Illuminate\Support\Facades\Mail::raw(
                        "New Proforma Created\n\n" .
                        "File Number: {$proforma->file_number}\n" .
                        "Created By: {$posterName} ({$posterRole})\n" .
                        "Customer: {$proforma->customer_name}\n" .
                        "Phone: {$proforma->customer_phone_number}\n" .
                        "Brand: {$brandName}\n" .
                        "Model: {$proforma->model} ({$proforma->year})\n" .
                        "Type: " . ($proforma->isEteraCheretaMode() ? 'Etera Chereta' : 'Regular') . "\n" .
                        "Created At: " . now()->format('M d, Y h:i A'),
                        function ($message) use ($proforma) {
                            $message->to('251etera@gmail.com')
                                    ->subject("New Proforma #{$proforma->file_number} Created");
                        }
                    );
                }

                \App\Models\SentEmail::log(
                    'proforma_created',
                    '251etera@gmail.com',
                    'ETERA Admin',
                    null,
                    $proforma->id,
                    "New Proforma #{$proforma->file_number} Created",
                    'sent'
                );*/
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Failed to send new proforma email to 251etera@gmail.com', [
                    'proforma_id' => $proforma->id,
                    'error' => $e->getMessage(),
                ]);

              /*  try {
                    \App\Models\SentEmail::log(
                        'proforma_created',
                        '251etera@gmail.com',
                        'ETERA Admin',
                        null,
                        $proforma->id,
                        "New Proforma #{$proforma->file_number} Created",
                        'failed',
                        $e->getMessage()
                    );
                } catch (\Throwable $logEx) {
                    // Silently fail - don't break proforma creation
                }*/
            }
        });
    }

    public function brand()
    {
        return $this->belongsTo(Brand::class, 'car_brand_id');
    }

    public function getNumberOfProformasAttribute()
    {
        return $this->required_number_of_shops + $this->required_number_of_garages;
    }

    public function getApplicantsRemainingAttribute()
    {
        return $this->required_number_of_shops + $this->required_number_of_garages;
    }

    public function isGarageOnlyInsurance(): bool
    {
        return $this->proforma_type === 'insurance_garage_only';
    }

    public function isShopOnlyInsurance(): bool
    {
        return $this->proforma_type === 'insurance_shop_only';
    }

    public function isShopGarageInsurance(): bool
    {
        return $this->proforma_type === 'insurance_shop_garage';
    }

    public function getRemainingShopsAttribute()
    {
        if ($this->isGarageOnlyInsurance()) {
            return 0;
        }
        if ($this->isEteraCheretaMode()) {
            return '∞';
        }
        // Prefer withCount('applicationsFromShops') aggregate when the query eager-loaded it;
        // fall back to a count query so direct access stays correct.
        $appliedCount = $this->applications_from_shops_count ?? $this->applicationsFromShops()->count();
        return max(0, $this->required_number_of_shops - $appliedCount);
    }

    public function getRemainingGaragesAttribute()
    {
        if ($this->isShopOnlyInsurance()) {
            return 0;
        }
        $appliedCount = $this->applications_from_garages_count ?? $this->applicationsFromGarages()->count();
        return max(0, $this->required_number_of_garages - $appliedCount);
    }

    // ── Insurance partner quota ─────────────────────────────────────────────────
    // Returns the number of required-slots insurance has reserved via partner inboxes.
    // Admin float slots = required_total - insurance_quota - admin_inboxed.
    // Null (proformas created before this feature) = 0 (no insurance reservation).

    public function shopPartnerQuota(): int
    {
        return (int) ($this->insurance_shop_quota ?? 0);
    }

    public function garagePartnerQuota(): int
    {
        return (int) ($this->insurance_garage_quota ?? 0);
    }

    public function hasPartnerShopApplied(): bool
    {
        if (!\Illuminate\Support\Facades\Schema::hasColumn('proforma_applications', 'application_source')) {
            return false;
        }
        return $this->applications()->where('from', 'shop')->where('application_source', 'partner')->exists();
    }

    public function hasPartnerGarageApplied(): bool
    {
        if (!\Illuminate\Support\Facades\Schema::hasColumn('proforma_applications', 'application_source')) {
            return false;
        }
        return $this->applications()->where('from', 'garage')->where('application_source', 'partner')->exists();
    }

    // ── Admin inbox quota (each admin inbox entry = 1 dedicated slot) ──

    public function adminShopInboxCount(): int
    {
        return $this->inboxes()
            ->where('source', 'admin')
            ->whereHas('user', fn($q) => $this->isShopGarageInsurance()
                // Dual providers can be garage-role — they occupy shop-side slots
                ? $q->where('shop_garage', 1)
                : $q->where('role', 'shop'))
            ->count();
    }

    public function adminGarageInboxCount(): int
    {
        return $this->inboxes()
            ->where('source', 'admin')
            ->whereHas('user', fn($q) => $q->where('role', 'garage'))
            ->count();
    }

    public function adminShopApplicationsCount(): int
    {
        return $this->applications()->where('from', 'shop')->where('application_source', 'admin')->count();
    }

    public function adminGarageApplicationsCount(): int
    {
        return $this->applications()->where('from', 'garage')->where('application_source', 'admin')->count();
    }

    // ── Float (public) quota ──
    // = required - partnerQuota - (adminInboxRemaining + adminApplied)

    public function floatShopQuota(): int
    {
        return max(0, $this->required_number_of_shops
            - $this->shopPartnerQuota()
            - $this->adminShopApplicationsCount()
            - $this->adminShopInboxCount());
    }

    public function floatGarageQuota(): int
    {
        return max(0, $this->required_number_of_garages
            - $this->garagePartnerQuota()
            - $this->adminGarageApplicationsCount()
            - $this->adminGarageInboxCount());
    }

    public function publicShopApplicationsCount(): int
    {
        return $this->applications()->where('from', 'shop')->where('application_source', 'public')->count();
    }

    public function publicGarageApplicationsCount(): int
    {
        return $this->applications()->where('from', 'garage')->where('application_source', 'public')->count();
    }

    public function parts()
    {
        return $this->hasMany(ProformaPart::class)->latest();
    }

    /**
     * Calculate parts pricing progress across all shop applications.
     * Returns ['filled' => int, 'total' => int].
     *
     * Example: 3 required shops × 10 parts = 30 total slots.
     * If 2 shops fully filled (20) + 1 partial with 5 = 25/30.
     */
    public function partsPricingProgress(): array
    {
        if ($this->isGarageOnlyInsurance()) {
            return ['filled' => 0, 'total' => 0];
        }

        $totalParts = $this->parts()->count();
        if ($totalParts === 0) {
            return ['filled' => 0, 'total' => 0];
        }

        $requiredShops   = (int) ($this->required_number_of_shops ?? 0);
        $requiredGarages = (int) ($this->required_number_of_garages ?? 0);
        $isEteraChereta  = ($requiredShops + $requiredGarages) === 0;

        if ($isEteraChereta) {
            $shopAppCount   = $this->applications()->where('from', 'shop')->count();
            $totalSlots     = $shopAppCount * $totalParts;
        } else {
            $totalSlots     = $totalParts * max(1, $requiredShops);
        }

        $filledParts = (int) $this->applications()
            ->where('from', 'shop')
            ->sum('filled_parts_count');

        return ['filled' => $filledParts, 'total' => (int) $totalSlots];
    }

    /**
     * Per-part pricing progress for the admin parts modal.
     * Returns array keyed by proforma_part id:
     *   [part_id => ['priced' => int, 'required' => int]]
     *
     * "required" is the requested number of shop proformas (each group = 1 slot).
     * For Etera-Chereta (unbounded) it falls back to the number of shop applications.
     * A part counts as priced once per distinct application that submitted a real
     * price row for it (unit_price > 0 or encrypted) — PDF-only applications cover
     * every part, matching the filled_parts_count logic in the controller.
     */
    public function partPricingStats(): array
    {
        if ($this->isGarageOnlyInsurance() || $this->parts->isEmpty()) {
            return [];
        }

        $requiredShops = (int) ($this->required_number_of_shops ?? 0);
        $required = $this->isEteraCheretaMode()
            ? $this->applications->where('from', 'shop')->count()
            : $requiredShops;

        // Applications that submitted a full PDF cover every part.
        $pdfApplicationIds = $this->applications()
            ->where('from', 'shop')
            ->whereHas('pdf')
            ->pluck('id');

        $applicationIdsByCarPartId = \App\Models\ProformaPartPrice::where('proforma_id', $this->id)
            ->where(function ($query) {
                $query->where('unit_price', '>', 0)
                      ->orWhere('price_is_encrypted', true);
            })
            ->get(['car_part_id', 'application_id'])
            ->groupBy('car_part_id');

        // Prices link to parts through CarPart rows named 'ppart_{proforma_part_id}'
        // (see ProformaApplicationController::store). Skip the lookup entirely when
        // there are no price rows to attribute.
        $carPartIdByName = $applicationIdsByCarPartId->isEmpty()
            ? collect()
            : \App\Models\CarPart::whereIn(
                'name',
                $this->parts->map(fn ($part) => 'ppart_' . $part->id)
            )->pluck('id', 'name');

        $stats = [];
        foreach ($this->parts as $part) {
            $carPartId = $carPartIdByName['ppart_' . $part->id] ?? null;

            $pricedApplicationIds = $carPartId !== null && isset($applicationIdsByCarPartId[$carPartId])
                ? $applicationIdsByCarPartId[$carPartId]->pluck('application_id')
                : collect();

            $stats[$part->id] = [
                'priced'   => $pricedApplicationIds->merge($pdfApplicationIds)->unique()->count(),
                'required' => $required,
            ];
        }

        return $stats;
    }

    // Removed broken insurance() relationship - insurance_id column doesn't exist
    // Use poster() relationship instead, and check poster->role == 'insurance'

    public function poster()
    {
        return $this->belongsTo(User::class, 'poster_id');
    }

    public function processedBy()
    {
        return $this->belongsTo(User::class, 'processed_by');
    }

    public function images()
    {
        return $this->hasMany(Image::class)->latest();
    }

    public function videos()
    {
        return $this->hasMany(Video::class)->latest();
    }

    public function audios()
    {
        return $this->hasMany(Audio::class)->latest();
    }

    public function allowedApplicants()
    {
        return $this->hasMany(AllowedApplicants::class, 'proforma_id');
    }

    public function isFromInsurance()
    {
        return in_array($this->poster->role, ['insurance', 'insurance_agent']);
    }

    public function isFromOthers()
    {
        return !in_array($this->poster->role, ['insurance', 'insurance_agent']);
    }

    public function applications()
    {
        return $this->hasMany(ProformaApplication::class, 'proforma_id')->latest();
    }

    public function canBeAppliedByShop()
    {
        if ($this->isGarageOnlyInsurance()) {
            return false;
        }
        if ($this->isEteraCheretaMode()) {
            return true;
        }
        if ($this->required_number_of_shops == 0) {
            return false;
        }
        if ($this->isShopGarageInsurance()) {
            return $this->applications()->where('from', 'shop')->count() < $this->required_number_of_shops;
        }
        if ($this->isFromInsurance()) {
            // For group-based proformas: a slot is open when fewer groups are fully priced
            // than required. Using application count is wrong because partial fills produce
            // extra applications without claiming new groups.
            $totalParts = $this->parts()->count();
            if ($totalParts > 0) {
                $completePriceGroups = \App\Models\ProformaPartPrice::where('proforma_id', $this->id)
                    ->whereNotNull('inbox_group')
                    ->select('inbox_group')
                    ->groupBy('inbox_group')
                    ->havingRaw('COUNT(DISTINCT car_part_id) >= ?', [$totalParts])
                    ->pluck('inbox_group');
                $pdfGroups = $this->applications()
                    ->where('from', 'shop')
                    ->whereNotNull('inbox_group')
                    ->whereHas('pdf')
                    ->pluck('inbox_group');
                $completeGroups = $completePriceGroups->merge($pdfGroups)->unique()->count();
                return $completeGroups < $this->required_number_of_shops;
            }
            return ($this->required_number_of_shops - $this->applications()->where('from', 'shop')->count()) > 0;
        }
        return ($this->number_of_proformas - $this->applications()->where('from', 'shop')->count()) > 0;
    }

    public function canBeAppliedByGarage()
    {
        if ($this->isShopOnlyInsurance()) {
            return false;
        }
        if ($this->isGarageOnlyInsurance() || $this->isFromInsurance()) {
            return ($this->required_number_of_garages - $this->applications()->where('from', 'garage')->count()) > 0;
        }
        return false;
    }

    public function isApplicableBy(User $applicant)
    {
        // Etera-Chereta timer expiry check
        if ($this->isEteraCheretaMode() && $this->timer_expires_at && now()->isAfter($this->timer_expires_at)) {
            return false;
        }

        // Etera-Chereta: unlimited applicants
        if ($this->isEteraCheretaMode()) {
            return ($applicant->role === 'shop' && $this->canBeAppliedByShop())
                || ($applicant->role === 'garage' && $this->canBeAppliedByGarage());
        }

        $isDualGarageAsShop = $this->isShopGarageInsurance()
            && $applicant->role === 'garage'
            && $applicant->shop_garage == 1;

        if ($applicant->role === 'shop' || $isDualGarageAsShop) {
            if ($this->isShopGarageInsurance() && $applicant->shop_garage != 1) return false;
            if (!$this->canBeAppliedByShop()) return false;

            $isInsuranceInboxed = $this->inboxes()
                ->where('user_id', $applicant->id)->where('source', 'insurance')->exists();
            $isAdminInboxed = !$isInsuranceInboxed && $this->inboxes()
                ->where('user_id', $applicant->id)->where('source', 'admin')->exists();

            if ($isInsuranceInboxed) {
                // Allow up to insurance_shop_quota partners to apply before slot closes
                if (!\Illuminate\Support\Facades\Schema::hasColumn('proforma_applications', 'application_source')) {
                    return !$this->hasPartnerShopApplied();
                }
                $appliedCount = $this->applications()
                    ->where('from', 'shop')->where('application_source', 'partner')->count();
                $quota = (int) ($this->insurance_shop_quota ?? 1);
                return $appliedCount < $quota;
            } elseif ($isAdminInboxed) {
                // Admin-designated slot: dedicated to this specific user
                return true;
            } else {
                // Public float slot: open if there is still an empty group to claim
                $groupService = new \App\Services\ProformaGroupService();
                return $groupService->autoAssignGroup($this) !== null;
            }
        }

        if ($applicant->role === 'garage') {
            if (!$this->canBeAppliedByGarage()) return false;

            $isInsuranceInboxed = $this->inboxes()
                ->where('user_id', $applicant->id)->where('source', 'insurance')->exists();
            $isAdminInboxed = !$isInsuranceInboxed && $this->inboxes()
                ->where('user_id', $applicant->id)->where('source', 'admin')->exists();

            if ($isInsuranceInboxed) {
                // Allow up to insurance_garage_quota partners to apply before slot closes
                if (!\Illuminate\Support\Facades\Schema::hasColumn('proforma_applications', 'application_source')) {
                    return !$this->hasPartnerGarageApplied();
                }
                $appliedCount = $this->applications()
                    ->where('from', 'garage')->where('application_source', 'partner')->count();
                $quota = (int) ($this->insurance_garage_quota ?? 1);
                return $appliedCount < $quota;
            } elseif ($isAdminInboxed) {
                return true;
            } else {
                // Public float slot: only open slots not already taken or reserved
                // by inboxes count — same math as applicationBlockReason().
                $applied = $this->applications()->where('from', 'garage')->count();
                return ($this->required_number_of_garages - $applied - $this->reservedSlotCount('garage')) > 0;
            }
        }

        return false;
    }

    /**
     * Why $user can NOT apply right now, or null if they can.
     * Inboxed (partner/admin) users and active partial-group shops keep their reserved slot;
     * public users only get slots that are neither filled nor reserved for an inbox.
     */
    public function applicationBlockReason(User $user): ?string
    {
        if (!in_array($this->status, ['pending', 'published', 'opened'], true)) {
            return 'This proforma has just been filled by another sparepart shop.';
        }

        if ($this->isEteraCheretaMode()) {
            return $this->isTimerExpired() ? 'The bidding time for this proforma has ended.' : null;
        }

        $isDual = $this->isShopGarageInsurance();
        $asShop = $user->role === 'shop' || ($isDual && $user->role === 'garage' && $user->shop_garage == 1);

        if ($isDual && $user->shop_garage != 1) {
            return 'This proforma is only available to dual-service providers.';
        }

        $required = (int) ($asShop ? $this->required_number_of_shops : $this->required_number_of_garages);
        if (!in_array($user->role, ['shop', 'garage'], true) || $required <= 0) {
            return 'This proforma is not open to your account type.';
        }

        $fullMessage = 'All open slots for this proforma are filled. The remaining slots are reserved for invited partners.';

        if (Partial::where('proforma_id', $this->id)->where('user_id', $user->id)->where('active', true)->exists()) {
            return null;
        }

        // Inbox rows are removed as soon as their slot is used, so an existing inbox = a reserved slot.
        if ($this->inboxes()->where('user_id', $user->id)->whereIn('source', ['insurance', 'admin'])->exists()) {
            return null;
        }

        // Group-based shop proformas: a public shop needs an empty, unreserved group.
        if ($asShop && !$isDual) {
            return (new \App\Services\ProformaGroupService())->autoAssignGroup($this) === null ? $fullMessage : null;
        }

        // Dual-service (as shop) and garages: count used slots plus slots still reserved by inboxes.
        $from = $asShop ? 'shop' : 'garage';
        $applied = $this->applications()->where('from', $from)->count();
        $reserved = $this->reservedSlotCount($from);

        return ($required - $applied - $reserved) > 0 ? null : $fullMessage;
    }

    /**
     * Slots still held for inboxed partners/admins of a given applicant type.
     * Each distinct insurance inbox_group reserves one slot; each admin inbox
     * reserves one slot; legacy ungrouped insurance inboxes reserve
     * max(1, partner quota - partner applications).
     */
    protected function reservedSlotCount(string $from): int
    {
        $asShop = $from === 'shop';

        $pending = $this->inboxes()
            ->whereIn('source', ['insurance', 'admin'])
            ->whereHas('user', fn ($q) => $asShop
                ? $q->where(fn ($q1) => $q1->where('role', 'shop')
                    ->orWhere(fn ($q2) => $q2->where('role', 'garage')->where('shop_garage', 1)))
                : $q->where('role', 'garage'))
            ->get(['source', 'inbox_group']);

        $reserved = $pending->where('source', 'insurance')->whereNotNull('inbox_group')->pluck('inbox_group')->unique()->count()
            + $pending->where('source', 'admin')->count();

        if ($pending->where('source', 'insurance')->whereNull('inbox_group')->isNotEmpty()) {
            $quota = $asShop ? $this->shopPartnerQuota() : $this->garagePartnerQuota();
            $partnerApplied = $this->applications()->where('from', $from)->where('application_source', 'partner')->count();
            $reserved += max(1, $quota - $partnerApplied);
        }

        return $reserved;
    }

    /** Proformas list URL for an applicant (used for graceful "go back" redirects). */
    public static function applicantListUrl(?User $user): string
    {
        return $user?->role === 'garage' ? '/garage/proformas' : '/spare-part-shops/proformas';
    }

    /**
     * Details-page guard: redirect shops/garages who can no longer apply back to their list.
     * Users who already applied may still open the page to view their submission.
     */
    public function detailsRedirectFor(?User $user): ?\Illuminate\Http\RedirectResponse
    {
        if (!$user || !in_array($user->role, ['shop', 'garage'], true) || $this->userAlreadyApplied($user->id)) {
            return null;
        }

        $reason = $this->applicationBlockReason($user);

        return $reason ? redirect(self::applicantListUrl($user))->with('error', $reason) : null;
    }

    public function numberOfInboxesSentToShops()
    {
        $count = 0;
        $this->inboxes?->each(function ($inbox) use (&$count) {
            if ($inbox->user?->role == 'shop') {
                $count++;
            }
        });

        return $count;
    }

    public function numberOfInboxesSentToGarages()
    {
        $count = 0;
        $this->inboxes?->each(function ($inbox) use (&$count) {
            if ($inbox->user?->role == 'garage') {
                $count++;
            }
        });

        return $count;
    }

    public function applicationsFromShops()
    {
        return $this->applications()->where('from', 'shop');
    }

    public function applicationsFromGarages()
    {
        return $this->applications()->where('from', 'garage');
    }

    public function userAlreadyApplied($userId)
    {
        return $this->applications()->where('application_by', $userId)->exists();
    }

    public function scopeFromInsurances($query)
    {
        if (auth()->check() && auth()->user()->role === 'shop') {
            $brands = auth()->user()->brands()->pluck('brand_id')->toArray();
    
            return $query->whereHas('poster', function ($query) {
                $query->whereIn('role', ['insurance', 'insurance_agent']);
            })->when(!empty($brands), function ($q) use ($brands) {
                return $q->whereIn('car_brand_id', $brands);
            });
        }
    
        return $query->whereHas('poster', function ($query) {
            $query->whereIn('role', ['insurance', 'insurance_agent']);
        });
    }
    

    public function scopeFromOthers($query)
    {
        $brands = [];
        if (auth()->check() && auth()->user()->role === 'shop') {
            $brands = auth()->user()->brands()->pluck('brand_id');

            return $query->whereHas('poster', function ($query) {
                $query->whereIn('role', ['business_owner', 'garage', 'others']);
            })->whereIn('car_brand_id', $brands);
        }

        return $query->whereHas('poster', function ($query) {
            $query->whereIn('role', ['business_owner', 'garage', 'others']);
        });
    }

    public function scopeNotTaken($query)
    {
    }

    public function selected()
    {
        return ProformaSelection::where('proforma_id', $this->id)->where('active', true)->exists();
    }

    public function selectedBy()
{
    return $this->hasOne(ProformaSelection::class)->where('active', true);
}


    public function verify()
    {
        $this->update(['status' => 'completed']);
        $this->update(['verified' => true]);
    }

    public function isSentTo(User $user)
    {
        return $this->inboxes()->where('user_id', $user->id)->exists();
    }

    public function isTimerExpired()
    {
        // Check if this is Etera-Chereta mode (required_number_of_shops = 0)
        if (!$this->isEteraCheretaMode()) {
            return false;
        }
        return $this->timer_expires_at && $this->timer_expires_at->isPast();
    }

    public function getRemainingTime()
    {
        if (!$this->isEteraCheretaMode()) {
            return null;
        }
        
        if (!$this->timer_expires_at) {
            return null;
        }
        
        $now = now();
        if ($this->timer_expires_at->isPast()) {
            return 0;
        }
        
        return $now->diffInSeconds($this->timer_expires_at, false);
    }

    public function inboxes()
    {
        return $this->hasMany(Inbox::class);
    }

    public function partials()
    {
        return $this->hasMany(\App\Models\Partial::class);
    }

    public function selections()
    {
        return $this->hasMany(ProformaSelection::class, 'proforma_id');
    }

    // New relationship for ProformaInvoice
    public function proformaInvoice()
    {
        return $this->hasOne(ProformaInvoice::class);
    }
    
    public function scheduleAutoSelection()
    {
        if ($this->isEteraCheretaMode() && $this->timer_expires_at) {
            $delay = $this->timer_expires_at->diffInSeconds(now());
            if ($delay > 0) {
                \App\Jobs\AutoSelectProformaOffers::dispatch($this->id)->delay(now()->addSeconds($delay));
            }
        }
    }

    public function getFormattedRemainingTime()
    {
        if (!$this->isEteraCheretaMode()) {
            return 'Not applicable';
        }
        if (!$this->timer_expires_at) {
            return 'Not set';
        }
        if ($this->timer_expires_at->isPast()) {
            return 'Expired';
        }
        $remaining = $this->timer_expires_at->diffInSeconds(now());
        $hours = floor($remaining / 3600);
        $minutes = floor(($remaining % 3600) / 60);
        return sprintf('%02d:%02d', $hours, $minutes);
    }

    /**
     * Check if this proforma is in Etera-Chereta mode.
     * Etera-Chereta requires BOTH shops AND garages to be 0.
     * Garage-only insurance (shops=0, garages>0) is NOT Etera-Chereta.
     */
    public function isEteraCheretaMode()
    {
        return $this->required_number_of_shops == 0 && $this->required_number_of_garages == 0;
    }

    public function activityLogs()
    {
        return $this->hasMany(ProformaActivityLog::class)->latest();
    }

    /**
     * Calculate proforma price using the same logic as /verify route
     * Returns the total amount that would be charged
     */
    public function calculatePrice(bool $ignoreOverride = false)
    {
        // Admin-set per-file insurance rate override (NET rate, pre-VAT)
        $costOverride = $ignoreOverride
            ? null
            : \App\Models\InsuranceCostOverride::where('proforma_id', $this->id)->value('amount');

        $latestCost = \App\Models\Cost::orderBy('created_at', 'desc')->first();
        if (!$latestCost) {
            return 0;
        }

        $vatRate = 0.15;
        $requiredShops = (int) ($this->required_number_of_shops ?? 0);
        $requiredGarages = (int) ($this->required_number_of_garages ?? 0);

        // Explicit insurance subtypes always use insurance billing
        if ($this->proforma_type && str_starts_with($this->proforma_type, 'insurance_')) {
            if ($this->insured) {
                return 0;
            }

            $perProformaCost = $costOverride !== null
                ? (float) $costOverride
                : (float) ($latestCost->insurance_proforma ?? 0);
            if ($perProformaCost <= 0) {
                return 0;
            }

            // Public applicants (no inbox) get inbox_group = NULL — each still
            // occupies one slot, so count them as their own groups.
            $filledGroups = \App\Models\ProformaApplication::where('proforma_id', $this->id)
                ->whereNotNull('inbox_group')
                ->distinct()
                ->pluck('inbox_group')
                ->count()
                + \App\Models\ProformaApplication::where('proforma_id', $this->id)
                    ->whereNull('inbox_group')
                    ->count();

            $totalParts = $this->parts()->count();
            $isGarageOnly = $this->isGarageOnlyInsurance();
            $isDualService = $this->isShopGarageInsurance();

            if ($isGarageOnly) {
                return round($perProformaCost * $filledGroups, 2);
            } elseif ($isDualService && $totalParts > 0) {
                $partsFilled = (int) \App\Models\ProformaApplication::where('proforma_id', $this->id)
                    ->where('from', 'shop')
                    ->sum('filled_parts_count');

                $shopPortion = $perProformaCost * ($partsFilled / $totalParts);

                // Garage is charged per filled group (each group includes a garage application)
                $garagePortion = $perProformaCost * $filledGroups;

                return round($garagePortion, 2);
            } elseif ($totalParts > 0) {
                $partsFilled = (int) \App\Models\ProformaApplication::where('proforma_id', $this->id)
                    ->where('from', 'shop')
                    ->sum('filled_parts_count');

                return round($perProformaCost * ($partsFilled / $totalParts), 2);
            }

            return round($perProformaCost * $filledGroups, 2);
        }

        // Legacy type determination by counts
        if ($requiredShops > 0 && $requiredGarages == 0) {
            $type = 'regular';
        } elseif ($requiredShops == 3 && $requiredGarages == 3) {
            $type = 'insurance';
        } elseif (($requiredShops + $requiredGarages) == 0) {
            $type = 'etera_chereta';
        } else {
            $type = 'unknown';
        }

        $totalAmount = 0;

        // ===== REGULAR TYPE =====
        if ($type === 'regular') {
            $filledApplications = \App\Models\ProformaApplication::where('proforma_id', $this->id)->get();
            $count = $filledApplications->count();
            if ($count > 0) {
                $unitField = "{$count}_proforma_cost";
                $totalAmount = (float) ($latestCost->$unitField ?? 0);
            }
        }
        // ===== INSURANCE TYPE (legacy 3+3) =====
        elseif ($type === 'insurance') {
            if (!$this->insured) {
                $perProformaCost = $costOverride !== null
                    ? (float) $costOverride
                    : (float) ($latestCost->insurance_proforma ?? 0);
                $totalParts = $this->parts()->count();

                // Public applicants (no inbox) get inbox_group = NULL — each still
                // occupies one slot, so count them as their own groups.
                $filledGroups = \App\Models\ProformaApplication::where('proforma_id', $this->id)
                    ->whereNotNull('inbox_group')
                    ->distinct()
                    ->pluck('inbox_group')
                    ->count()
                    + \App\Models\ProformaApplication::where('proforma_id', $this->id)
                        ->whereNull('inbox_group')
                        ->count();

                if ($totalParts > 0 && $perProformaCost > 0) {
                    $partsFilled = (int) \App\Models\ProformaApplication::where('proforma_id', $this->id)
                        ->where('from', 'shop')
                        ->sum('filled_parts_count');

                    $shopPortion = $perProformaCost * ($partsFilled / $totalParts);

                    // Garage is charged per filled group (each group includes a garage application)
                    $garagePortion = $perProformaCost * $filledGroups;
                    $totalAmount = round($shopPortion + $garagePortion, 2);
                } else {
                    $totalAmount = $perProformaCost * $filledGroups;
                }
            }
        }
        // ===== ETERA CHERETA =====
        elseif ($type === 'etera_chereta') {
            $totalAmount = (float) ($latestCost->etera_chereta_cost ?? 0);
        }

        return $totalAmount;
    }
}
