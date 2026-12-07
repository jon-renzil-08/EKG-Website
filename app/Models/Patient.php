<?php
namespace App\Models;

use App\Services\WorklistSender;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class Patient extends Model
{
  use HasFactory;
  use SoftDeletes;

  protected $fillable = [
    'name',
    'age',
    'birth_date',
    'height',
    'gender',
    'pacemaker',
    'source',
    'patient_code',
    'isInWorklist',
  ];

  protected $casts = [
    'birth_date' => 'date',
  ];

  // Nomor Rekam Medis Untuk Rumah Sakit Keluarga Sehat Pati
  // protected static function booted()
  // {
  //     static::creating(function ($patient) {
  //         // Otomatis masuk worklist kalau status belum ditentukan
  //         if ($patient->isInWorklist === null) {
  //             $patient->isInWorklist = 1;
  //         }

  //         // Kode sudah diisi (mis. dari alat EKG atau SIMRS): jangan diubah
  //         if (!empty($patient->patient_code)) {
  //             return;
  //         }

  //         // Format: "YY NNNNNN" -> 2 digit tahun, spasi, 6 digit nomor urut
  //         $yearPrefix = now()->format('y');   // contoh: "26"

  //         $lastCode = Patient::withTrashed()
  //             ->whereRaw('patient_code REGEXP ?', ['^' . $yearPrefix . ' [0-9]{6}$'])
  //             ->orderByDesc('patient_code')
  //             ->value('patient_code');

  //         // "26 000123" -> ambil angka setelah "26 " (mulai karakter ke-4)
  //         $lastNumber = $lastCode
  //             ? (int) substr($lastCode, 3)
  //             : 0;

  //         $patient->patient_code = $yearPrefix . ' ' . str_pad(
  //             $lastNumber + 1,
  //             6,
  //             '0',
  //             STR_PAD_LEFT
  //         );
  //     });
  // }



  // Nomor Rekam Medis untuk Rumah Sakit Keluarga Sehat Rembang
  // protected static function booted()
  // {
  //     static::creating(function ($patient) {
  //         // Otomatis masuk worklist kalau status belum ditentukan
  //         if ($patient->isInWorklist === null) {
  //             $patient->isInWorklist = 1;
  //         }

  //         // Kode sudah diisi (mis. dari alat EKG atau SIMRS): jangan diubah
  //         if (!empty($patient->patient_code)) {
  //             return;
  //         }

  //         // Format: "YYNNNNNNNN" -> 2 digit tahun + 8 digit nomor urut (10 digit, tanpa spasi)
  //         $yearPrefix = now()->format('y');   // contoh: "26"

  //         $lastCode = Patient::withTrashed()
  //             ->whereRaw('patient_code REGEXP ?', ['^' . $yearPrefix . '[0-9]{8}$'])
  //             ->orderByDesc('patient_code')
  //             ->value('patient_code');

  //         // "2600000123" -> ambil angka setelah "26" (mulai karakter ke-3)
  //         $lastNumber = $lastCode
  //             ? (int) substr($lastCode, 2)
  //             : 0;

  //         $patient->patient_code = $yearPrefix . str_pad(
  //             $lastNumber + 1,
  //             8,
  //             '0',
  //             STR_PAD_LEFT
  //         );
  //     });
  // }

  // Nomor Rekam Medis untuk Rumah Sakit Karitas Weetabula
  protected static function booted()
  {
    static::creating(function ($patient) {
      // Otomatis masuk worklist kalau status belum ditentukan
      if ($patient->isInWorklist === null) {
        $patient->isInWorklist = 1;
      }

      // Kode sudah diisi (mis. dari alat EKG atau SIMRS): jangan diubah
      if (!empty($patient->patient_code)) {
        return;
      }

      // Format: 6 digit angka (contoh: 000001), mengikuti format SIMRS
      $lastCode = Patient::withTrashed()
        ->whereRaw('patient_code REGEXP ?', ['^[0-9]{6}$'])
        ->orderByDesc('patient_code')
        ->value('patient_code');

      $lastNumber = $lastCode ? (int) $lastCode : 0;

      $patient->patient_code = str_pad($lastNumber + 1, 6, '0', STR_PAD_LEFT);
    });


    // Kirim ke Worklist otomatis saat pasien dibuat, jika fitur diaktifkan
    static::created(function ($patient) {
      if (!$patient->isInWorklist) {      // null, 0, atau false -> jadikan 1
        $patient->isInWorklist = 1;
      }
      Log::info('created terpanggil, pasien ' . $patient->id
        . ' isInWorklist=' . var_export($patient->isInWorklist, true)
        . ' console=' . var_export(app()->runningInConsole(), true));

      // lewati saat seeder/artisan, dan kalau fitur dimatikan
      if (app()->runningInConsole() || !config('services.worklist.auto')) {
        return;
      }
      if ((int) $patient->isInWorklist !== 1) {
        return;
      }

      try {
        [$ok, $message] = WorklistSender::send($patient);
        Log::info('Worklist otomatis pasien ' . $patient->id . ': ' . ($ok ? 'berhasil' : 'gagal: ' . $message));
      } catch (\Throwable $e) {
        Log::warning('Worklist otomatis error: ' . $e->getMessage());
      }
    });
  }

  public function ekgResults()
  {
    return $this->hasMany(EkgResult::class);
  }

  public function getQrPayloadAttribute()
  {
    // kode, nama, umur, tinggi, jenis kelamin (dipisah tab)
    return implode("\t", [
      $this->patient_code,
      $this->name,
      $this->age,
      $this->height,
      $this->gender,
    ]);
  }

  public function getQrSvgAttribute(): string
  {
    return Cache::rememberForever('patient_qr_v1_' . md5($this->qr_payload), function () {
      $renderer = new ImageRenderer(
        new RendererStyle(200, 1),
        new SvgImageBackEnd()
      );
      $svg = trim((new Writer($renderer))->writeString($this->qr_payload));

      // Buang deklarasi XML supaya aman dipakai inline di HTML
      $svg = preg_replace('/^<\?xml[^>]*\?>\s*/', '', $svg);

      return $svg;
    });
  }
}
