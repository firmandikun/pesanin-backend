<?php

namespace App\Support\Video;

use Illuminate\Support\Facades\Http;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Builds a vertical 720×1280 product video from the product's own photos with ffmpeg: each photo on a blurred
 * copy of itself with a slow zoom, cross-fades between photos, text overlays per template and a closing card.
 * No AI: the content is the seller's real product photos (aigc_label = false).
 *
 * spec: images (urls, ≤5), title, price, original_price?, bullets (≤3), shop_name?, cta?
 */
class VideoRenderer
{
    public const W = 720;

    public const H = 1280;

    private const FPS = 30;

    private const SEG = 3.0;     // seconds per photo

    private const FADE = 0.4;    // cross-fade

    private const END = 2.5;     // closing card

    private string $font;

    private string $fontRegular;

    public function __construct(private ?string $ffmpeg = null)
    {
        $this->ffmpeg ??= (string) config('services.shopee_video.ffmpeg', 'ffmpeg');
        $this->font = resource_path('fonts/PlusJakartaSans_800ExtraBold.ttf');
        $this->fontRegular = resource_path('fonts/PlusJakartaSans_600SemiBold.ttf');
    }

    public static function duration(int $photos): int
    {
        $n = max(1, min(5, $photos));

        return (int) ceil($n * self::SEG + self::END - $n * self::FADE);
    }

    /** @return array{duration: int, size: int} */
    public function render(string $template, array $spec, string $out): array
    {
        $dir = sys_get_temp_dir().'/pvid_'.bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);
        try {
            $images = $this->download(array_slice(array_values(array_filter($spec['images'] ?? [])), 0, 5), $dir);
            if (! $images) {
                throw new RuntimeException('Produk ini belum punya foto yang bisa dipakai.');
            }
            [$args, $total] = $this->command($template, $spec, $images, $dir, $out);
            $p = new Process(array_merge([$this->ffmpeg, '-y', '-hide_banner', '-loglevel', 'error'], $args));
            $p->setTimeout(300);
            $p->run();
            if (! $p->isSuccessful() || ! is_file($out)) {
                throw new RuntimeException('Gagal membuat video: '.mb_substr(trim($p->getErrorOutput()), -300));
            }

            return ['duration' => (int) ceil($total), 'size' => filesize($out)];
        } finally {
            foreach (glob($dir.'/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($dir);
        }
    }

    /** @return string[] local paths */
    private function download(array $urls, string $dir): array
    {
        $out = [];
        foreach ($urls as $i => $url) {
            if (is_file($url)) { // local file (tests)
                $out[] = $url;

                continue;
            }
            $res = Http::timeout(30)->retry(2, 500)->get($url);
            if ($res->successful() && strlen($res->body()) > 100) {
                $path = "{$dir}/img{$i}";
                file_put_contents($path, $res->body());
                $out[] = $path;
            }
        }

        return $out;
    }

    /** @return array{0: string[], 1: float} ffmpeg arguments after the binary, total seconds */
    private function command(string $template, array $spec, array $images, string $dir, string $out): array
    {
        $n = count($images);
        $W = self::W;
        $H = self::H;
        $frames = (int) round(self::SEG * self::FPS);
        $args = [];
        foreach ($images as $img) {
            array_push($args, '-i', $img);
        }
        $endStart = $n * (self::SEG - self::FADE);
        $total = $endStart + self::END;
        array_push($args, '-f', 'lavfi', '-i', 'color=c=0xfe551b:s='.$W.'x'.$H.':r='.self::FPS.':d='.self::END);
        array_push($args, '-f', 'lavfi', '-i', 'anullsrc=r=44100:cl=stereo');

        $f = [];
        foreach (range(0, $n - 1) as $k) {
            // Photo on a darkened, blurred copy of itself; zoom slowly in (even photos) or out (odd photos).
            $z = $k % 2 === 0 ? "1+0.07*on/{$frames}" : "1.07-0.07*on/{$frames}";
            $f[] = "[{$k}:v]scale={$W}:{$H}:force_original_aspect_ratio=increase,crop={$W}:{$H},boxblur=24:2,eq=brightness=-0.12[bg{$k}]";
            $f[] = "[{$k}:v]scale=660:860:force_original_aspect_ratio=decrease[fg{$k}]";
            $f[] = "[bg{$k}][fg{$k}]overlay=(W-w)/2:(H-h)/2-20,scale=".($W * 2).':'.($H * 2).",zoompan=z='{$z}':x='iw/2-(iw/zoom/2)':y='ih/2-(ih/zoom/2)':d={$frames}:s={$W}x{$H}:fps=".self::FPS.",setsar=1,format=yuv420p[v{$k}]";
        }
        $f[] = "[{$n}:v]format=yuv420p,setsar=1[vend]";
        $prev = 'v0';
        for ($k = 1; $k <= $n; $k++) {
            $next = $k < $n ? "v{$k}" : 'vend';
            $off = round($k * (self::SEG - self::FADE), 3);
            $f[] = "[{$prev}][{$next}]xfade=transition=fade:duration=".self::FADE.":offset={$off}[x{$k}]";
            $prev = "x{$k}";
        }

        $draw = $this->overlays($template, $spec, $n, $endStart, $dir);
        $f[] = "[{$prev}]".($draw ? implode(',', $draw) : 'null').'[vout]';

        array_push($args,
            '-filter_complex', implode(';', $f),
            '-map', '[vout]', '-map', ($n + 1).':a',
            '-t', (string) round($total, 2),
            '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '23', '-pix_fmt', 'yuv420p', '-r', (string) self::FPS,
            '-c:a', 'aac', '-b:a', '96k', '-movflags', '+faststart', $out,
        );

        return [$args, $total];
    }

    /** drawbox/drawtext filters for the template. */
    private function overlays(string $template, array $spec, int $n, float $endStart, string $dir): array
    {
        $onPhotos = "lt(t\\,{$endStart})";
        $onEnd = "gte(t\\,{$endStart})";
        $d = [];
        $title = $this->wrap((string) ($spec['title'] ?? ''), 24, 2);
        $price = (int) ($spec['price'] ?? 0);
        $orig = (int) ($spec['original_price'] ?? 0);

        // Top band with the product name on every photo.
        $d[] = "drawbox=x=0:y=0:w=iw:h=250:color=black@0.45:t=fill:enable='{$onPhotos}'";
        $d[] = $this->text($dir, 'title', $title, 46, 'white', 'x=48:y=70', $onPhotos, $this->font);

        if ($template === 'promo' && $orig > $price && $price > 0) {
            $pct = (int) round(($orig - $price) / $orig * 100);
            $d[] = $this->text($dir, 'badge', "HEMAT {$pct}%", 44, '0x1a1f2e', 'x=w-tw-48:y=290', $onPhotos, $this->font, '0xffd43b', 22);
            $d[] = $this->text($dir, 'orig', 'dari '.$this->rp($orig), 34, 'white', 'x=48:y=h-300', $onPhotos, $this->fontRegular, 'black@0.55', 14);
        }
        if ($price > 0) {
            $d[] = $this->text($dir, 'price', $this->rp($price), 64, 'white', 'x=48:y=h-220', $onPhotos, $this->font, '0xfe551b', 24);
        }
        if ($template === 'fitur') {
            foreach (array_slice(array_values(array_filter($spec['bullets'] ?? [])), 0, $n) as $k => $b) {
                $from = round($k * (self::SEG - self::FADE) + 0.3, 2);
                $to = round(($k + 1) * (self::SEG - self::FADE), 2);
                $d[] = $this->text($dir, "b{$k}", $this->wrap('• '.$b, 26, 2), 40, '0x1a1f2e', 'x=48:y=h-420', "between(t\\,{$from}\\,{$to})", $this->font, 'white@0.92', 22);
            }
        }

        // Closing card.
        $shop = trim((string) ($spec['shop_name'] ?? ''));
        $cta = $this->wrap((string) (($spec['cta'] ?? '') ?: 'Klik keranjang kuning dan checkout sekarang'), 22, 3);
        $d[] = $this->text($dir, 'endt', $this->wrap((string) ($spec['title'] ?? ''), 22, 3), 50, 'white', 'x=(w-tw)/2:y=h/2-260', $onEnd, $this->font);
        if ($price > 0) {
            $d[] = $this->text($dir, 'endp', $this->rp($price), 76, '0xfe551b', 'x=(w-tw)/2:y=h/2-20', $onEnd, $this->font, 'white', 26);
        }
        $d[] = $this->text($dir, 'endc', $cta, 38, 'white', 'x=(w-tw)/2:y=h/2+170', $onEnd, $this->fontRegular);
        if ($shop !== '') {
            $d[] = $this->text($dir, 'ends', $shop, 32, 'white@0.85', 'x=(w-tw)/2:y=h-160', $onEnd, $this->fontRegular);
        }

        return $d;
    }

    /** drawtext from a text file (no escaping of user text inside the filter graph). */
    private function text(string $dir, string $name, string $text, int $size, string $color, string $pos, string $enable, string $font, ?string $box = null, int $pad = 0): string
    {
        $file = "{$dir}/{$name}.txt";
        file_put_contents($file, $text);
        $s = "drawtext=fontfile='".$this->esc($font)."':textfile='".$this->esc($file)."':expansion=none:fontsize={$size}:fontcolor={$color}:line_spacing=10:{$pos}:enable='{$enable}'";
        $s .= $box ? ":box=1:boxcolor={$box}:boxborderw={$pad}" : ':shadowcolor=black@0.5:shadowx=2:shadowy=2';

        return $s;
    }

    private function esc(string $path): string
    {
        return str_replace(['\\', ':', "'"], ['\\\\', '\\:', "\\'"], $path);
    }

    private function wrap(string $text, int $width, int $lines): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        $out = explode("\n", wordwrap($text, $width, "\n", true));
        if (count($out) > $lines) {
            $out = array_slice($out, 0, $lines);
            $out[$lines - 1] = rtrim(mb_substr($out[$lines - 1], 0, $width - 1)).'…';
        }

        return implode("\n", $out);
    }

    private function rp(int $n): string
    {
        return 'Rp'.number_format($n, 0, ',', '.');
    }
}
