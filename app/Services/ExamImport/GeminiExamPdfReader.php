<?php

namespace App\Services\ExamImport;

use App\Contracts\ExamPdfReader;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Google Gemini ile kurum PDF'i okuma (1 Ekim 2026) - Vertex AI uzerinden.
 *
 * Neden Vertex AI, AI Studio anahtari degil: Google Cloud'un 300$ deneme
 * kredisi Mart 2026'dan beri AI Studio'daki Gemini API'yi KAPSAMIYOR,
 * yalnizca Vertex AI'yi. Ayrica Vertex AI musteri verisini egitimde
 * kullanmaz ve bolge (europe-west4 gibi) secilebilir - PDF'te ogrenci adlari
 * var (README SS14, KVKK).
 *
 * Kimlik: hizmet hesabi JSON anahtari -> imzali JWT -> 1 saatlik erisim
 * jetonu. Jeton yalnizca bellekte tutulur (lambda omru); veritabani
 * onbellegine kimlik bilgisi yazilmaz. Ayni PDF on bir istekte tekrar
 * gonderilir; Gemini'nin ortuk onbellegi ayni onekin (PDF ilk parcada)
 * tekrarini indirimli sayar.
 *
 * Sema ExamPdfSchema'dan; Gemini'nin responseSchema'si OpenAPI alt kumesi
 * oldugu icin cevrilir (anyOf[T,null] -> nullable, additionalProperties
 * yok, alan sirasi propertyOrdering ile).
 */
class GeminiExamPdfReader implements ExamPdfReader
{
    private const KAPSAM = 'https://www.googleapis.com/auth/cloud-platform';

    /** @var array{jeton:string,bitis:int}|null */
    private static ?array $jeton = null;

    public function provider(): string
    {
        return 'gemini';
    }

    public function readIndex(string $pdf, array $dersler): array
    {
        return $this->iste($pdf, ExamPdfSchema::indexPrompt($dersler), ExamPdfSchema::index($dersler));
    }

    public function readCard(string $pdf, int $sayfa, string $ad, array $dersler): array
    {
        return $this->iste($pdf, ExamPdfSchema::cardPrompt($sayfa, $ad, $dersler), ExamPdfSchema::card($dersler));
    }

    /** JSON Schema -> Gemini responseSchema (OpenAPI alt kumesi). */
    public static function schema(array $sema): array
    {
        if (isset($sema['anyOf'])) {
            $turler = array_column($sema['anyOf'], 'type');
            $asil = collect($sema['anyOf'])->first(fn ($s) => ($s['type'] ?? null) !== 'null');

            return self::schema($asil) + (in_array('null', $turler, true) ? ['nullable' => true] : []);
        }

        $sonuc = array_intersect_key($sema, array_flip(['type', 'enum', 'required', 'description']));

        if (isset($sema['properties'])) {
            $sonuc['properties'] = array_map(fn ($s) => self::schema($s), $sema['properties']);
            $sonuc['propertyOrdering'] = array_keys($sema['properties']);
        }

        if (isset($sema['items'])) {
            $sonuc['items'] = self::schema($sema['items']);
        }

        return $sonuc;
    }

    /**
     * Dusunme derinligi (5 Ekim 2026). Gemini 3 ve sonrasi varsayilanda uzun
     * dusunuyor ve bir karne (~50 konu satiri) 50 saniyeyi asiyordu; is bir
     * tablo aktarimi. EXAM_AI_EFFORT (Claude ile ortak, varsayilan low)
     * thinkingLevel olur. 2.x modellerde alan farkli; hic gonderilmez.
     *
     * @return array<string,mixed>
     */
    public static function thinking(string $model): array
    {
        $seviye = (string) config('services.exam_ai.effort');

        if (! preg_match('/^gemini-(\d+)/', $model, $m) || (int) $m[1] < 3
            || ! in_array($seviye, ['minimal', 'low', 'medium', 'high'], true)) {
            return [];
        }

        return ['thinkingConfig' => ['thinkingLevel' => $seviye]];
    }

    /** @return array<string,mixed> */
    private function iste(string $pdf, string $istem, array $sema): array
    {
        $proje = config('services.google_vertex.project');
        $bolge = config('services.google_vertex.location') ?: 'global';
        $model = config('services.exam_ai.gemini_model');

        if (blank($proje) || blank($model)) {
            throw new ExamPdfReadException('Gemini için GOOGLE_VERTEX_PROJECT ve EXAM_AI_GEMINI_MODEL tanımlı olmalı.');
        }

        $sunucu = $bolge === 'global' ? 'aiplatform.googleapis.com' : "{$bolge}-aiplatform.googleapis.com";
        $adres = "https://{$sunucu}/v1/projects/{$proje}/locations/{$bolge}/publishers/google/models/{$model}:generateContent";

        try {
            // expect=false: govde 1 MB'i asinca cURL "Expect: 100-continue"
            // ekliyor ve Google onu 417 ile reddediyor (1 Ekim 2026, canlida).
            $yanit = Http::withToken($this->erisimJetonu())->withOptions(['expect' => false])->timeout(50)->post($adres, [
                'systemInstruction' => ['parts' => [['text' => ExamPdfSchema::system()]]],
                // PDF ilk parcada: on bir istekte ayni onek, ortuk onbellek.
                'contents' => [['role' => 'user', 'parts' => [
                    ['inlineData' => ['mimeType' => 'application/pdf', 'data' => base64_encode($pdf)]],
                    ['text' => $istem],
                ]]],
                'generationConfig' => [
                    'temperature' => 0,
                    'responseMimeType' => 'application/json',
                    'responseSchema' => self::schema($sema),
                ] + self::thinking($model),
            ]);
        } catch (ExamPdfReadException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('Deneme PDF okuma (Gemini) basarisiz', ['error' => $e->getMessage()]);

            if (ExamPdfReadException::isTimeout($e)) {
                throw ExamPdfReadException::timeout($e);
            }

            throw ExamPdfReadException::transient('Yapay zekâ servisine ulaşılamadı: ' . $e->getMessage(), $e, 5);
        }

        if (! $yanit->successful()) {
            Log::error('Deneme PDF okuma (Gemini): API hatasi', ['status' => $yanit->status(), 'body' => $yanit->body()]);

            throw ExamPdfReadException::forStatus($yanit->status(), match ($yanit->status()) {
                404 => "Gemini modeli bulunamadı ({$model}). EXAM_AI_GEMINI_MODEL'i Vertex AI Model Garden'daki adla değiştirin.",
                403 => self::yasakNedeni($yanit),
                429 => 'Gemini kotası doldu ya da servis yoğun; biraz sonra yeniden denenecek.',
                default => 'Yapay zekâ servisi hata döndü (' . $yanit->status() . ')'
                    . (filled($yanit->json('error.message')) ? ': ' . mb_strimwidth((string) $yanit->json('error.message'), 0, 200, '…') : '.'),
            });
        }

        $aday = $yanit->json('candidates.0');
        $durak = $aday['finishReason'] ?? null;

        if ($durak !== null && $durak !== 'STOP') {
            throw new ExamPdfReadException($durak === 'MAX_TOKENS'
                ? 'Sayfa tek seferde okunamadı (çıktı sınırı); "Devam et" ile tekrar deneyin.'
                : "Yapay zekâ bu sayfayı okumayı reddetti ({$durak}).");
        }

        // Dusunen modellerde dusunce parcalari (thought) cevaba dahil degil.
        $metin = collect($aday['content']['parts'] ?? [])
            ->reject(fn ($p) => $p['thought'] ?? false)
            ->pluck('text')->implode('');

        $veri = json_decode($metin, true);

        if (! is_array($veri)) {
            throw new ExamPdfReadException('Yapay zekâ geçerli bir sonuç döndürmedi.');
        }

        return $veri;
    }

    /**
     * 403'un asil sebebi (4 Aralik 2026). Google'in cevabindaki ErrorInfo
     * gerekcesi okunur; eskiden her 403 ayni genel cumleydi ve 17 Kasim'a
     * kadar calisan kurulum durunca yonetici neye bakacagini bilemedi.
     * Faturalandirma kapaninca (deneme suresi/kredisi biter) Vertex 403 doner;
     * API ve rol ayarlari yerinde olsa da.
     */
    public static function yasakNedeni(\Illuminate\Http\Client\Response $yanit): string
    {
        $gerekce = collect((array) $yanit->json('error.details', []))->pluck('reason')->filter()->first();
        $google = (string) $yanit->json('error.message', '');
        $kucuk = mb_strtolower($google);

        return match (true) {
            $gerekce === 'BILLING_DISABLED' || str_contains($kucuk, 'billing') =>
                'Google Cloud faturalandırması kapalı: deneme süresi ya da kredisi bitmiş olabilir. Google Cloud Console → Faturalandırma\'dan hesabı etkinleştirin (ücretli hesaba yükseltin), sonra "Devam et".',
            $gerekce === 'SERVICE_DISABLED' || str_contains($kucuk, 'has not been used') || str_contains($kucuk, 'is disabled') =>
                'Vertex AI API bu projede kapalı. Google Cloud Console → API\'ler ve Hizmetler\'den "Vertex AI API"yi etkinleştirin, sonra "Devam et".',
            $gerekce === 'IAM_PERMISSION_DENIED' || str_contains($kucuk, 'aiplatform.') =>
                'Hizmet hesabının Vertex AI izni yok: Google Cloud Console → IAM\'de hizmet hesabına "Vertex AI User" rolünü verin, sonra "Devam et".',
            default => 'Vertex AI erişimi reddedildi'
                . ($google !== '' ? ': ' . mb_strimwidth($google, 0, 200, '…') : '. Projede Vertex AI API açık mı, hizmet hesabına "Vertex AI User" rolü verildi mi?'),
        };
    }

    /** Hizmet hesabi anahtariyla OAuth erisim jetonu (JWT bearer akisi). */
    private function erisimJetonu(): string
    {
        if (self::$jeton !== null && self::$jeton['bitis'] > time() + 60) {
            return self::$jeton['jeton'];
        }

        $ham = (string) config('services.google_vertex.credentials');
        // Vercel'e tek satir girilebilsin diye base64 de kabul edilir.
        $kimlik = json_decode(str_starts_with(ltrim($ham), '{') ? $ham : (string) base64_decode($ham, true), true);

        if (! is_array($kimlik) || empty($kimlik['client_email']) || empty($kimlik['private_key'])) {
            throw new ExamPdfReadException('GOOGLE_VERTEX_CREDENTIALS geçerli bir hizmet hesabı anahtarı (JSON) değil.');
        }

        $simdi = time();
        $hedef = $kimlik['token_uri'] ?? 'https://oauth2.googleapis.com/token';
        $parca = fn (array $v) => rtrim(strtr(base64_encode(json_encode($v)), '+/', '-_'), '=');
        $imzasiz = $parca(['alg' => 'RS256', 'typ' => 'JWT']) . '.' . $parca([
            'iss' => $kimlik['client_email'],
            'scope' => self::KAPSAM,
            'aud' => $hedef,
            'iat' => $simdi,
            'exp' => $simdi + 3600,
        ]);

        if (! openssl_sign($imzasiz, $imza, $kimlik['private_key'], OPENSSL_ALGO_SHA256)) {
            throw new ExamPdfReadException('Hizmet hesabı anahtarı okunamadı (private_key).');
        }

        $yanit = Http::asForm()->timeout(15)->post($hedef, [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $imzasiz . '.' . rtrim(strtr(base64_encode($imza), '+/', '-_'), '='),
        ]);

        if (! $yanit->successful() || blank($yanit->json('access_token'))) {
            Log::error('Gemini: erisim jetonu alinamadi', ['status' => $yanit->status(), 'body' => $yanit->body()]);

            throw new ExamPdfReadException('Google hizmet hesabıyla giriş yapılamadı (' . $yanit->status() . ').');
        }

        self::$jeton = ['jeton' => $yanit->json('access_token'), 'bitis' => $simdi + (int) $yanit->json('expires_in', 3600)];

        return self::$jeton['jeton'];
    }

    /** Testler arasinda bellekteki jetonu sifirlar. */
    public static function forgetToken(): void
    {
        self::$jeton = null;
    }
}
