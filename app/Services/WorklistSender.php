<?php

namespace App\Services;

use App\Models\Patient;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class WorklistSender
{
    /** @return array{0: bool, 1: string} [berhasil, pesan] */
    public static function send(Patient $patient): array
    {
        try {
            $response = Http::timeout(5)->post(config('services.worklist.url'), [
                'patient_id'   => $patient->patient_code,
                'patient_name' => $patient->name,
                'age'          => $patient->age,
                'birth_date'   => $patient->birth_date
                    ? Carbon::parse($patient->birth_date)->format('Ymd')
                    : null,
                'gender'       => $patient->gender,
                'study_date'   => now()->format('Ymd'),
            ]);
        } catch (\Throwable $e) {
            Log::warning('Worklist: middleware tidak terjangkau: ' . $e->getMessage());
            return [false, 'Middleware tidak terjangkau. Pastikan aplikasi EKG berjalan.'];
        }

        if (!$response->successful()) {
            Log::warning('Worklist: gagal membuat worklist: ' . $response->body());
            return [false, 'Gagal membuat DICOM Worklist.'];
        }

        return [true, 'Pasien berhasil ditambahkan ke Worklist.'];
    }
}
