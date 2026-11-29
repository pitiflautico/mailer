<?php

namespace Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportFileUploads\GenerateSignedUploadUrl;
use Tests\TestCase;

/** The Livewire upload endpoint must not store scripts (webshell attempts in production, 2026). */
class LivewireUploadTest extends TestCase
{
    private function upload(UploadedFile $file)
    {
        Storage::fake('tmp-for-tests'); // the disk Livewire uses for temporary uploads under tests
        $url = app(GenerateSignedUploadUrl::class)->forLocal();

        return $this->withHeaders(['Accept' => 'application/json'])->post($url, ['files' => [$file]]);
    }

    public function test_php_files_are_rejected(): void
    {
        $response = $this->upload(UploadedFile::fake()->createWithContent('shell.php', '<?php system($_GET["c"]);'));

        $response->assertStatus(422);
        $this->assertSame([], Storage::disk('tmp-for-tests')->allFiles());
    }

    public function test_php_disguised_as_gif_is_rejected(): void
    {
        $response = $this->upload(UploadedFile::fake()->createWithContent('x.php', "GIF89a;\n<?php echo 1;"));

        $response->assertStatus(422);
    }

    public function test_images_are_accepted(): void
    {
        $this->upload(UploadedFile::fake()->image('photo.png'))->assertOk();
    }
}
