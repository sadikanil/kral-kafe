<?php

namespace Tests\Feature;

use App\Contracts\ExamPdfReader;
use App\Services\ExamImport\ExamPdfReadException;
use App\Services\ExamImport\ExamPdfSchema;
use App\Services\ExamImport\GeminiExamPdfReader;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Gemini okuyucusu (Vertex AI) - ag yok, Http::fake.
 *
 * Dogrulanan: hizmet hesabiyla imzali JWT -> erisim jetonu, Vertex adresi
 * (global / bolgesel), PDF ilk parcada, sema cevirisi, hata metinleri.
 */
class GeminiExamPdfReaderTest extends TestCase
{
    private string $anahtar;

    protected function setUp(): void
    {
        parent::setUp();
        GeminiExamPdfReader::forgetToken();

        $ozel = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($ozel, $pem);
        $this->anahtar = (string) openssl_pkey_get_details($ozel)['key'];

        config([
            'services.google_vertex.project' => 'kral-kafe-test',
            'services.google_vertex.location' => 'global',
            // Vercel'e tek satir: base64.
            'services.google_vertex.credentials' => base64_encode(json_encode([
                'type' => 'service_account',
                'client_email' => 'okuyucu@kral-kafe-test.iam.gserviceaccount.com',
                'private_key' => $pem,
                'token_uri' => 'https://oauth2.googleapis.com/token',
            ])),
            'services.exam_ai.gemini_model' => 'gemini-test-flash',
        ]);
    }

    protected function tearDown(): void
    {
        GeminiExamPdfReader::forgetToken();
        parent::tearDown();
    }

    private function sahte(array $gemini, int $durum = 200): void
    {
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'erisim-jetonu', 'expires_in' => 3599]),
            '*aiplatform.googleapis.com/*' => Http::response($gemini, $durum),
        ]);
    }

    private function cevap(array $veri, string $durak = 'STOP'): array
    {
        return ['candidates' => [[
            'content' => ['role' => 'model', 'parts' => [
                ['text' => 'dusunce', 'thought' => true],
                ['text' => json_encode($veri)],
            ]],
            'finishReason' => $durak,
        ]]];
    }

    public function test_the_card_request_signs_in_and_sends_the_pdf_first(): void
    {
        $this->sahte($this->cevap(['name' => 'ELİF YILDIRIM', 'class' => '12-A', 'score' => 409.027, 'ranks' => [], 'subjects' => [], 'topics' => []]));

        $sonuc = (new GeminiExamPdfReader)->readCard('%PDF-1.7 sahte', 4, 'ELİF YILDIRIM', ['tyt_kimya' => 'TYT Kimya']);

        $this->assertSame('ELİF YILDIRIM', $sonuc['name']);

        Http::assertSent(function (Request $r) {
            if (! str_contains($r->url(), 'oauth2.googleapis.com')) {
                return false;
            }
            [$baslik, $govde, $imza] = explode('.', $r['assertion']);
            $iddia = json_decode(base64_decode(strtr($govde, '-_', '+/')), true);
            $gecerli = openssl_verify("{$baslik}.{$govde}", base64_decode(strtr($imza, '-_', '+/')), $this->anahtar, OPENSSL_ALGO_SHA256);

            return $r['grant_type'] === 'urn:ietf:params:oauth:grant-type:jwt-bearer'
                && $iddia['iss'] === 'okuyucu@kral-kafe-test.iam.gserviceaccount.com'
                && $iddia['scope'] === 'https://www.googleapis.com/auth/cloud-platform'
                && $gecerli === 1;
        });

        Http::assertSent(function (Request $r) {
            if (! str_contains($r->url(), 'aiplatform')) {
                return false;
            }
            $parcalar = $r['contents'][0]['parts'];

            return $r->url() === 'https://aiplatform.googleapis.com/v1/projects/kral-kafe-test/locations/global/publishers/google/models/gemini-test-flash:generateContent'
                && $r->hasHeader('Authorization', 'Bearer erisim-jetonu')
                && $parcalar[0]['inlineData'] === ['mimeType' => 'application/pdf', 'data' => base64_encode('%PDF-1.7 sahte')]
                && str_contains($parcalar[1]['text'], '4. sayfadaki')
                && $r['generationConfig']['responseMimeType'] === 'application/json'
                && $r['generationConfig']['temperature'] === 0
                && str_contains($r['systemInstruction']['parts'][0]['text'], 'tahmin etme');
        });
    }

    /** Gemini 3+: dusunme seviyesi EXAM_AI_EFFORT'tan; eski modelde alan yok (5 Ekim 2026). */
    public function test_the_thinking_level_is_low_for_gemini_3_and_absent_for_older_models(): void
    {
        config(['services.exam_ai.effort' => 'low']);
        $this->assertSame(['thinkingConfig' => ['thinkingLevel' => 'low']], GeminiExamPdfReader::thinking('gemini-3.8-flash'));
        $this->assertSame([], GeminiExamPdfReader::thinking('gemini-2.5-flash'));
        $this->assertSame([], GeminiExamPdfReader::thinking('gemini-test-flash'));

        config(['services.exam_ai.effort' => 'max']);
        $this->assertSame([], GeminiExamPdfReader::thinking('gemini-3.8-flash'));

        config(['services.exam_ai.effort' => 'low', 'services.exam_ai.gemini_model' => 'gemini-3.8-flash']);
        $this->sahte($this->cevap(['name' => 'A', 'class' => null, 'score' => null, 'ranks' => [], 'subjects' => [], 'topics' => []]));
        (new GeminiExamPdfReader)->readCard('%PDF-1.7 sahte', 4, 'A', ['tyt_kimya' => 'TYT Kimya']);

        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'aiplatform')
            && $r['generationConfig']['thinkingConfig'] === ['thinkingLevel' => 'low']);
    }

    /** 50 sn asimi okunur mesaj ve "yeniden denenebilir" isareti (5 Ekim 2026). */
    public function test_a_timeout_is_marked_retryable(): void
    {
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'erisim-jetonu', 'expires_in' => 3599]),
            '*aiplatform.googleapis.com/*' => fn () => throw new \Illuminate\Http\Client\ConnectionException(
                'cURL error 28: Operation timed out after 50001 milliseconds with 0 bytes received'),
        ]);

        try {
            (new GeminiExamPdfReader)->readCard('%PDF-1.7 sahte', 4, 'A', ['tyt_kimya' => 'TYT Kimya']);
            $this->fail('Zaman asimi hata vermeliydi.');
        } catch (ExamPdfReadException $e) {
            $this->assertSame('Sayfa 50 saniyede okunamadı (zaman aşımı).', $e->getMessage());
            $this->assertTrue($e->transient);
        }
    }

    /** Kota (429) ve 5xx gecici: aktarim durmaz, beklenip tekrarlanir; 404 kalici. */
    public function test_quota_and_server_errors_are_transient(): void
    {
        $this->sahte(['error' => ['message' => 'x']], 429);

        try {
            (new GeminiExamPdfReader)->readCard('%PDF-1.7 sahte', 4, 'A', ['tyt_kimya' => 'TYT Kimya']);
            $this->fail('Hata vermeliydi.');
        } catch (ExamPdfReadException $e) {
            $this->assertSame([true, 15], [$e->transient, $e->pause]);
        }

        $sunucu = ExamPdfReadException::forStatus(503, 'x');
        $this->assertSame([true, 5], [$sunucu->transient, $sunucu->pause]);
        $this->assertFalse(ExamPdfReadException::forStatus(404, 'x')->transient);
    }

    public function test_the_token_is_reused_across_pages(): void
    {
        $this->sahte($this->cevap(['name' => 'A', 'class' => null, 'score' => null, 'ranks' => [], 'subjects' => [], 'topics' => []]));
        $okuyucu = new GeminiExamPdfReader;

        $okuyucu->readCard('%PDF', 1, 'A', []);
        $okuyucu->readCard('%PDF', 2, 'A', []);

        Http::assertSentCount(3);
    }

    public function test_a_regional_location_uses_the_regional_host(): void
    {
        config(['services.google_vertex.location' => 'europe-west4']);
        $this->sahte($this->cevap(['exam' => [], 'participants' => [], 'students' => []]));

        (new GeminiExamPdfReader)->readIndex('%PDF', []);

        Http::assertSent(fn (Request $r) => $r->url() === 'https://europe-west4-aiplatform.googleapis.com/v1/projects/kral-kafe-test/locations/europe-west4/publishers/google/models/gemini-test-flash:generateContent');
    }

    public function test_the_schema_is_translated_to_the_gemini_subset(): void
    {
        $sema = GeminiExamPdfReader::schema(ExamPdfSchema::card(['tyt_kimya' => 'TYT Kimya']));
        $json = json_encode($sema);

        $this->assertStringNotContainsString('anyOf', $json);
        $this->assertStringNotContainsString('additionalProperties', $json);
        $this->assertSame(['type' => 'string', 'nullable' => true], $sema['properties']['class']);
        $this->assertSame(['type' => 'integer', 'nullable' => true], $sema['properties']['ranks']['properties']['branch']['properties']['rank']);
        $this->assertSame(['tyt_kimya', 'other'], $sema['properties']['topics']['items']['properties']['subject_code']['enum']);
        $this->assertSame(['name', 'class', 'score', 'ranks', 'subjects', 'topics'], $sema['propertyOrdering']);
        $this->assertSame($sema['propertyOrdering'], $sema['required']);
    }

    public function test_an_unknown_model_names_the_setting_to_fix(): void
    {
        $this->sahte(['error' => ['code' => 404, 'message' => 'not found']], 404);

        $this->expectException(ExamPdfReadException::class);
        $this->expectExceptionMessage('EXAM_AI_GEMINI_MODEL');

        (new GeminiExamPdfReader)->readIndex('%PDF', []);
    }

    /** 4 Aralik 2026: 403'un gerekcesi Google'in cevabindan; deneme kredisi bitince faturalandirma. */
    public function test_a_forbidden_answer_names_the_real_cause(): void
    {
        $durumlar = [
            ['BILLING_DISABLED', 'This API method requires billing to be enabled.', 'faturalandırması kapalı'],
            ['SERVICE_DISABLED', 'Vertex AI API has not been used in project 1 before or it is disabled.', 'Vertex AI API bu projede kapalı'],
            ['IAM_PERMISSION_DENIED', "Permission 'aiplatform.endpoints.predict' denied on resource.", '"Vertex AI User" rolünü verin'],
            [null, 'Organization policy blocks this request.', 'Vertex AI erişimi reddedildi: Organization policy blocks this request.'],
        ];

        // Http::fake ust uste eklenir ve ilk eslesen kazanir: cevaplar sirayla.
        $sira = Http::sequence();
        foreach ($durumlar as [$gerekce, $mesaj]) {
            $sira->push(['error' => ['code' => 403, 'message' => $mesaj, 'status' => 'PERMISSION_DENIED',
                'details' => $gerekce ? [['@type' => 'type.googleapis.com/google.rpc.ErrorInfo', 'reason' => $gerekce]] : []]], 403);
        }
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'erisim-jetonu', 'expires_in' => 3599]),
            '*aiplatform.googleapis.com/*' => $sira,
        ]);

        foreach ($durumlar as [$gerekce, , $beklenen]) {
            try {
                (new GeminiExamPdfReader)->readIndex('%PDF', []);
                $this->fail('Hata bekleniyordu');
            } catch (ExamPdfReadException $e) {
                $this->assertStringContainsString($beklenen, $e->getMessage(), (string) $gerekce);
                $this->assertFalse($e->transient, 'yetki hatasi kendiliginden tekrar denenmez');
            }
        }
    }

    public function test_a_cut_off_answer_is_a_readable_error(): void
    {
        $this->sahte($this->cevap(['name' => 'A'], 'MAX_TOKENS'));

        $this->expectException(ExamPdfReadException::class);
        $this->expectExceptionMessage('çıktı sınırı');

        (new GeminiExamPdfReader)->readCard('%PDF', 1, 'A', []);
    }

    public function test_bad_credentials_are_reported_without_a_network_call(): void
    {
        Http::fake();
        config(['services.google_vertex.credentials' => 'bozuk']);

        try {
            (new GeminiExamPdfReader)->readIndex('%PDF', []);
            $this->fail('Hata bekleniyordu');
        } catch (ExamPdfReadException $e) {
            $this->assertStringContainsString('GOOGLE_VERTEX_CREDENTIALS', $e->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_the_provider_setting_selects_gemini(): void
    {
        config(['services.exam_ai.provider' => 'gemini']);
        $this->assertInstanceOf(GeminiExamPdfReader::class, app(ExamPdfReader::class));

        config(['services.exam_ai.provider' => null, 'services.anthropic.api_key' => null]);
        $this->assertInstanceOf(GeminiExamPdfReader::class, app(ExamPdfReader::class));
    }
}
