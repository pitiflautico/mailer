<?php

namespace Tests\Unit\Webmail;

use App\Webmail\Html\HtmlCleaner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class HtmlCleanerTest extends TestCase
{
    private function clean(string $html, bool $images = false, array $cid = []): string
    {
        return (new HtmlCleaner)->clean($html, $images, $cid)->html;
    }

    public static function xssPayloads(): array
    {
        return [
            'script tag' => ['<script>alert(1)</script>hola'],
            'script src' => ['<script src="https://evil.test/x.js"></script>'],
            'img onerror' => ['<img src="x" onerror="alert(1)">'],
            'svg onload' => ['<svg onload="alert(1)"><circle/></svg>'],
            'svg script' => ['<svg><script>alert(1)</script></svg>'],
            'body onload' => ['<body onload="alert(1)">x</body>'],
            'iframe' => ['<iframe src="https://evil.test"></iframe>'],
            'iframe srcdoc' => ['<iframe srcdoc="<script>alert(1)</script>"></iframe>'],
            'object' => ['<object data="x.swf"></object>'],
            'embed' => ['<embed src="x.swf">'],
            'form' => ['<form action="https://evil.test"><input name=p><button>go</button></form>'],
            'javascript href' => ['<a href="javascript:alert(1)">x</a>'],
            'javascript href case/tab' => ['<a href="JaVa&#x09;Script:alert(1)">x</a>'],
            'javascript href entity' => ['<a href="&#106;avascript:alert(1)">x</a>'],
            'data href' => ['<a href="data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg==">x</a>'],
            'vbscript href' => ['<a href="vbscript:msgbox(1)">x</a>'],
            'onclick' => ['<a href="https://ok.test" onclick="alert(1)">x</a>'],
            'onmouseover div' => ['<div onmouseover="alert(1)">x</div>'],
            'style expression' => ['<div style="width: expression(alert(1))">x</div>'],
            'style js url' => ['<div style="background: url(javascript:alert(1))">x</div>'],
            'style behavior' => ['<div style="behavior: url(x.htc)">x</div>'],
            'style import' => ['<style>@import "https://evil.test/x.css";</style>'],
            'style tag' => ['<style>body{display:none}</style>'],
            'meta refresh' => ['<meta http-equiv="refresh" content="0;url=https://evil.test">'],
            'base' => ['<base href="https://evil.test/">'],
            'link css' => ['<link rel="stylesheet" href="https://evil.test/x.css">'],
            'math' => ['<math><mi xlink:href="javascript:alert(1)">x</mi></math>'],
            'img data svg' => ['<img src="data:image/svg+xml,<svg onload=alert(1)>">'],
            'img javascript' => ['<img src="javascript:alert(1)">'],
            'nested broken' => ['<scr<script>ipt>alert(1)</scr</script>ipt>'],
            'noscript trick' => ['<noscript><p title="</noscript><img src=x onerror=alert(1)>"></noscript>'],
            'template' => ['<template><script>alert(1)</script></template>'],
            'textarea close' => ['<textarea></textarea><script>alert(1)</script>'],
            'xmp' => ['<xmp><script>alert(1)</script></xmp>'],
            'details ontoggle' => ['<details open ontoggle="alert(1)">x</details>'],
            'video onerror' => ['<video src=x onerror=alert(1)></video>'],
            'audio' => ['<audio src=x onerror=alert(1)></audio>'],
            'formaction' => ['<button formaction="javascript:alert(1)">x</button>'],
        ];
    }

    #[DataProvider('xssPayloads')]
    public function test_payload_is_neutralised(string $payload): void
    {
        foreach ([false, true] as $images) {
            $out = strtolower($this->clean($payload, $images));

            $this->assertDoesNotMatchRegularExpression('/<(script|iframe|object|embed|form|svg|math|style|link|meta|base|video|audio|button|input|textarea|noscript|template)\b/', $out, $payload);
            $this->assertDoesNotMatchRegularExpression('/\son\w+\s*=/', $out, $payload);
            $this->assertStringNotContainsString('javascript:', $out, $payload);
            $this->assertStringNotContainsString('vbscript:', $out, $payload);
            $this->assertStringNotContainsString('data:', $out, $payload);
            $this->assertStringNotContainsString('expression', $out, $payload);
            $this->assertStringNotContainsString('@import', $out, $payload);
        }
    }

    public function test_script_content_is_not_leaked_as_text(): void
    {
        $this->assertStringNotContainsString('alert', $this->clean('<p>a</p><script>alert(1)</script><style>p{}</style>'));
    }

    public function test_safe_formatting_is_preserved(): void
    {
        $out = $this->clean('<p style="color: #333; font-size: 14px">Hola <b>mundo</b></p><table width="100%"><tr><td align="center">x</td></tr></table>');

        $this->assertStringContainsString('<b>mundo</b>', $out);
        $this->assertStringContainsString('color: #333; font-size: 14px', $out);
        $this->assertStringContainsString('<td align="center">', $out);
    }

    public function test_dangerous_css_declarations_are_removed_but_safe_ones_kept(): void
    {
        $out = $this->clean('<div style="color: red; position: fixed; top:0; background: url(https://t.test/p.gif); width: calc(1px)">x</div>');

        $this->assertStringContainsString('color: red', $out);
        $this->assertStringNotContainsString('position', $out);
        $this->assertStringNotContainsString('url(', $out);
    }

    public function test_links_open_in_a_new_tab_without_opener(): void
    {
        $out = html_entity_decode($this->clean('<a href="https://ok.test/p?a=1" target="_self" rel="opener">x</a><a href="mailto:a@b.test">m</a>'));

        $this->assertStringContainsString('href="https://ok.test/p?a=1"', $out);
        $this->assertStringContainsString('href="mailto:a@b.test"', $out);
        $this->assertSame(2, substr_count($out, 'target="_blank"'));
        $this->assertSame(2, substr_count($out, 'rel="noopener noreferrer"'));
        $this->assertStringNotContainsString('_self', $out);
        $this->assertStringNotContainsString('rel="opener"', $out);
    }

    public function test_relative_links_and_protocol_relative_images_are_removed(): void
    {
        $out = $this->clean('<a href="/mail/api/folders">x</a><img src="//evil.test/p.gif"><img src="/mail/api/x">');

        $this->assertStringNotContainsString('href', $out);
        $this->assertStringNotContainsString('src=', $out);
    }

    public function test_remote_images_are_blocked_by_default_and_reported(): void
    {
        $result = (new HtmlCleaner)->clean('<p>Hi</p><img src="https://track.test/p.gif" alt="pixel">');

        $this->assertTrue($result->remoteImagesBlocked);
        $this->assertStringNotContainsString('track.test', $result->html);
    }

    public function test_remote_images_are_kept_when_allowed(): void
    {
        $result = (new HtmlCleaner)->clean('<img src="https://cdn.test/p.png">', true);

        $this->assertFalse($result->remoteImagesBlocked);
        $this->assertStringContainsString('https://cdn.test/p.png', $result->html);
    }

    public function test_no_remote_images_means_nothing_blocked(): void
    {
        $this->assertFalse((new HtmlCleaner)->clean('<p>sin imágenes</p>')->remoteImagesBlocked);
    }

    public function test_cid_images_resolve_to_the_attachment_url_even_when_remote_is_blocked(): void
    {
        $result = (new HtmlCleaner)->clean(
            '<img src="cid:logo@x"><img src="cid:unknown">',
            false,
            ['logo@x' => '/mail/api/messages/7/attachments/0'],
        );

        $this->assertStringContainsString('src="/mail/api/messages/7/attachments/0"', $result->html);
        $this->assertStringNotContainsString('cid:', $result->html);
        $this->assertFalse($result->remoteImagesBlocked);
    }

    public function test_html_with_head_and_body_wrappers_is_reduced_to_content(): void
    {
        $out = $this->clean('<html><head><title>Secreto</title><style>x{}</style></head><body><p>Contenido</p></body></html>');

        $this->assertStringContainsString('Contenido', $out);
        $this->assertStringNotContainsString('Secreto', $out);
    }
}
