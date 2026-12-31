<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\AdminController;
use App\Http\Requests\Admin\Kyc\ApproveKycRequest;
use App\Http\Requests\Admin\Kyc\IndexKycRequest;
use App\Http\Requests\Admin\Kyc\RejectKycRequest;
use App\Http\Resources\Admin\KycCollection;
use App\Http\Resources\Admin\KycResource;
use App\Models\Kyc;
use App\Services\Admin\KycService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;

class KycController extends AdminController
{
    public function __construct(
        protected KycService $service
    ) {
    }

    /**
     * List KYC
     */
    public function index(
        IndexKycRequest $request
    ): KycCollection {
        return new KycCollection(
            $this->service->index(
                $request->validated()
            )
        );
    }

    /**
     * KYC Details
     */
    public function show(
        Kyc $kyc
    ): JsonResponse {
        return $this->success(
            new KycResource(
                $this->service->show($kyc)
            )
        );
    }

    public function document(Kyc $kyc, string $type)
    {
        abort_unless(in_array($type, ['front', 'back', 'selfie'], true), 404);
        $path = match ($type) {
            'front' => $kyc->id_front,
            'back' => $kyc->id_back,
            'selfie' => $kyc->selfie,
        };
        abort_unless(is_string($path) && !str_starts_with($path, '/') && !preg_match('#(^|/)\.\.(/|$)#', str_replace('\\', '/', $path)), 404);
        abort_unless(str_starts_with($path, 'kyc/documents/') || str_starts_with($path, 'kyc/selfies/'), 404);
        foreach (['local', 'public'] as $disk) {
            if (Storage::disk($disk)->exists($path)) {
                return Storage::disk($disk)->response($path, headers: ['Cache-Control' => 'private, no-store']);
            }
        }
        abort(404);
    }

    /**
     * Approve KYC
     */
    public function approve(
        ApproveKycRequest $request,
        Kyc $kyc
    ): JsonResponse {
        $kyc = $this->service->approve(
            $kyc,
            $request->validated()
        );

        return $this->success(
            new KycResource($kyc),
            'KYC approved successfully.'
        );
    }

    /**
     * Reject KYC
     */
    public function reject(
        RejectKycRequest $request,
        Kyc $kyc
    ): JsonResponse {
        $kyc = $this->service->reject(
            $kyc,
            $request->validated()
        );

        return $this->success(
            new KycResource($kyc),
            'KYC rejected successfully.'
        );
    }

    /**
     * KYC Statistics
     */
    public function statistics(): JsonResponse
    {
        return $this->success(
            $this->service->statistics()
        );
    }
}
