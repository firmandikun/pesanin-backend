<?php

namespace App\Support\Video;

use Illuminate\Support\Facades\Http;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Sales feed image (JPEG) from a product photo with ffmpeg (same binary as the videos, no extra server packages).
 * Templates: promo (photo + colour panel + HEMAT badge), clean (catalogue card), bold (big headline on blurred photo),
 * split (colour column with bullets, photo right). Sizes 1:1, 3:4, 4:5, 9:16 (1080 wide).
 *
 * spec: image (url or local path), title, price?, original_price?, badge?, bullets[] (≤4), shop_name?, color? (hex)
 */
class FeedRenderer
{
    public const TEMPLATES = ['promo', 'clean', 'bold', 'split'];

    public const SIZES = ['1:1' => [1080, 1080], '3:4' => [1080, 1440], '4:5' => [1080, 1350], '9:16' => [1080, 1920]];

    private string $bold;

    private string $semi;

    public function __construct(private ?string $ffmpeg = null)
    {
        $this->ffmpeg ??= (string) config('services.shopee_video.ffmpeg', 'ffmpeg');
        $this->bold = resource_path('fonts/PlusJakartaSans_800ExtraBold.ttf');
        $this->semi = resource_path('fonts/PlusJakartaSans_600SemiBold.ttf');
    }

    /** @return string JPEG bytes */
    public function render(string $template, string $size, array $spec): string
    {
        if (! in_array($template, self::TEMPLATES, true) || ! isset(self::SIZES[$size])) {
            throw new RuntimeException('Template atau ukuran tidak dikenal.');
        }
        [$W, $H] = self::SIZES[$size];
        $dir = sys_get_temp_dir().'/pfeed_'.bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);
        try {
            $img = $this->fetch((string) ($spec['image'] ?? ''), $dir);
            $out = "{$dir}/out.jpg";
            $color = $this->color((string) ($spec['color'] ?? ''));
            $graph = $this->{$template}($W, $H, $spec, $color, $dir);
            $p = new Process([$this->ffmpeg, '-y', '-hide_banner', '-loglevel', 'error', '-i', $img,
                '-filter_complex', $graph, '-map', '[out]', '-frames:v', '1', '-q:v', '3', $out]);
            $p->setTimeout(60);
            $p->run();
            if (! $p->isSuccessful() || ! is_file($out)) {
                throw new RuntimeException('Gagal membuat foto feed: '.mb_substr(trim($p->getErrorOutput()), -300));
            }

            return (string) file_get_contents($out);
        } finally {
            foreach (glob($dir.'/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($dir);
        }
    }

    private function promo(int $W, int $H, array $s, string $c, string $dir): string
    {
        $ph = (int) round($H * 0.34);
        $top = $H - $ph;
        $m = 64;
        $f = ["[0:v]scale={$W}:{$H}:force_original_aspect_ratio=increase,crop={$W}:{$H},setsar=1",
            "drawbox=x=0:y={$top}:w=iw:h={$ph}:color={$c}:t=fill"];
        $f[] = $this->text($dir, 't', $this->wrap($s['title'] ?? '', 26, 2), 62, 'white', "x={$m}:y=".($top + 44), $this->bold);
        if ($p = (int) ($s['price'] ?? 0)) {
            $f[] = $this->text($dir, 'p', $this->rp($p), 64, 'white', "x={$m}:y=".($H - 120), $this->bold);
            if (($o = (int) ($s['original_price'] ?? 0)) > $p) {
                $f[] = $this->text($dir, 'o', 'dari '.$this->rp($o), 32, 'white@0.85', "x=w-tw-{$m}:y=".($H - 100), $this->semi);
            }
        }
        if ($pct = $this->pct($s)) {
            $f[] = $this->text($dir, 'd', "HEMAT {$pct}%", 52, '0x1a1f2e', "x=w-tw-{$m}:y=".($top - 110), $this->bold, '0xffd43b', 24);
        }
        if ($b = trim((string) ($s['badge'] ?? ''))) {
            $f[] = $this->text($dir, 'b', mb_strtoupper($b), 32, $c, "x={$m}:y={$m}", $this->bold, 'white', 18);
        }
        if ($sh = trim((string) ($s['shop_name'] ?? ''))) {
            $f[] = $this->text($dir, 's', $sh, 28, 'white', "x=w-tw-{$m}:y=".($m + 14), $this->semi, 'black@0.4', 12);
        }

        return implode(',', $f).'[out]';
    }

    private function clean(int $W, int $H, array $s, string $c, string $dir): string
    {
        $m = 72;
        $textH = (int) round($H * 0.30);
        $bw = $W - $m * 2;
        $bh = $H - $m * 2 - $textH;
        $y = $m + $bh + 44;
        $g = "color=c=0xf7f4f0:s={$W}x{$H}:d=1[bg];"
            ."[0:v]scale={$bw}:{$bh}:force_original_aspect_ratio=increase,crop={$bw}:{$bh},setsar=1[ph];"
            .'[bg]drawbox=x='.($m + 6).':y='.($m + 14).":w={$bw}:h={$bh}:color=black@0.10:t=fill[bg2];"
            ."[bg2][ph]overlay={$m}:{$m}";
        $f = [$g];
        if ($b = trim((string) ($s['badge'] ?? ''))) {
            $f[] = $this->text($dir, 'b', mb_strtoupper($b), 28, 'white', 'x='.($m + 24).':y='.($m + 24), $this->bold, $c, 16);
        }
        $f[] = $this->text($dir, 't', $this->wrap($s['title'] ?? '', 18, 2), 54, '0x1c1c1e', "x={$m}:y={$y}", $this->bold);
        $by = $y + 150;
        foreach (array_slice(array_values(array_filter($s['bullets'] ?? [])), 0, 2) as $i => $bl) {
            $f[] = $this->text($dir, "l{$i}", '•  '.$this->wrap($bl, 34, 1), 30, '0x78746f', "x={$m}:y=".($by + $i * 46), $this->semi);
        }
        if ($p = (int) ($s['price'] ?? 0)) {
            $f[] = $this->text($dir, 'p', $this->rp($p), 56, $c, "x=w-tw-{$m}:y={$y}", $this->bold);
            if (($o = (int) ($s['original_price'] ?? 0)) > $p) {
                $f[] = $this->text($dir, 'o', 'dari '.$this->rp($o), 28, '0x78746f', "x=w-tw-{$m}:y=".($y + 76), $this->semi);
            }
        }
        if ($sh = trim((string) ($s['shop_name'] ?? ''))) {
            $f[] = $this->text($dir, 's', mb_strtoupper($sh), 24, '0x78746f', "x={$m}:y=h-".($m - 6), $this->semi);
        }

        return implode(',', $f).'[out]';
    }

    private function bold(int $W, int $H, array $s, string $c, string $dir): string
    {
        $m = 64;
        $pw = (int) round($W * 0.72);
        $phh = (int) round($H * 0.50);
        $py = (int) round($H * 0.25);
        $g = '[0:v]split[a][b];'
            ."[a]scale={$W}:{$H}:force_original_aspect_ratio=increase,crop={$W}:{$H},boxblur=30:3,eq=brightness=-0.22,setsar=1[bg];"
            ."[b]scale={$pw}:{$phh}:force_original_aspect_ratio=decrease,setsar=1[fg];"
            ."[bg][fg]overlay=(W-w)/2:{$py}";
        $f = [$g];
        $head = trim((string) (($s['headline'] ?? '') ?: ($s['title'] ?? '')));
        $f[] = $this->text($dir, 't', $this->wrap(mb_strtoupper($head), 18, 2), 76, 'white', "x=(w-tw)/2:y={$m}", $this->bold);
        $yb = $py + $phh + 40;
        if ($p = (int) ($s['price'] ?? 0)) {
            $f[] = $this->text($dir, 'p', $this->rp($p), 66, 'white', "x=(w-tw)/2:y={$yb}", $this->bold, $c, 26);
            $yb += 130;
        }
        $sub = trim((string) ($s['badge'] ?? '')) ?: (($pct = $this->pct($s)) ? "Hemat {$pct}%" : '');
        if ($sub !== '') {
            $f[] = $this->text($dir, 'b', mb_strtoupper($sub), 36, '0xffd43b', "x=(w-tw)/2:y={$yb}", $this->bold);
        }

        return implode(',', $f).'[out]';
    }

    private function split(int $W, int $H, array $s, string $c, string $dir): string
    {
        $lw = (int) round($W * 0.46);
        $rw = $W - $lw;
        $m = 56;
        $g = "color=c={$c}:s={$W}x{$H}:d=1[bg];"
            ."[0:v]scale={$rw}:{$H}:force_original_aspect_ratio=increase,crop={$rw}:{$H},setsar=1[ph];"
            ."[bg][ph]overlay={$lw}:0";
        $f = [$g];
        $y = $m;
        if ($sh = trim((string) ($s['shop_name'] ?? ''))) {
            $f[] = $this->text($dir, 's', mb_strtoupper($sh), 24, 'white@0.8', "x={$m}:y={$y}", $this->semi);
            $y += 56;
        }
        $title = $this->wrap($s['title'] ?? '', 11, 4);
        $f[] = $this->text($dir, 't', $title, 56, 'white', "x={$m}:y={$y}", $this->bold);
        $y += (substr_count($title, "\n") + 1) * 76 + 30;
        foreach (array_slice(array_values(array_filter($s['bullets'] ?? [])), 0, 4) as $i => $bl) {
            $txt = $this->wrap($bl, 22, 2);
            $f[] = $this->text($dir, "l{$i}", '•  '.str_replace("\n", "\n    ", $txt), 30, 'white', "x={$m}:y={$y}", $this->semi);
            $y += (substr_count($txt, "\n") + 1) * 42 + 16;
        }
        $yb = $H - $m - 90;
        if ($b = trim((string) ($s['badge'] ?? ''))) {
            $f[] = $this->text($dir, 'b', mb_strtoupper($b), 26, $c, "x={$m}:y=".($yb - 100), $this->bold, 'white', 14);
        }
        if ($p = (int) ($s['price'] ?? 0)) {
            $f[] = $this->text($dir, 'p', $this->rp($p), 60, 'white', "x={$m}:y={$yb}", $this->bold);
            if (($o = (int) ($s['original_price'] ?? 0)) > $p) {
                $f[] = $this->text($dir, 'o', 'dari '.$this->rp($o), 28, 'white@0.85', "x={$m}:y=".($yb - 40), $this->semi);
            }
        }

        return implode(',', $f).'[out]';
    }

    private function fetch(string $src, string $dir): string
    {
        if ($src === '') {
            throw new RuntimeException('Produk ini belum punya foto.');
        }
        if (is_file($src)) { // local file (tests)
            return $src;
        }
        $res = Http::timeout(30)->retry(2, 500)->get($src);
        if (! $res->successful() || strlen($res->body()) < 100) {
            throw new RuntimeException('Foto produk tidak bisa diunduh.');
        }
        file_put_contents("{$dir}/img", $res->body());

        return "{$dir}/img";
    }

    private function text(string $dir, string $name, string $text, int $size, string $color, string $pos, string $font, ?string $box = null, int $pad = 0): string
    {
        $file = "{$dir}/{$name}.txt";
        file_put_contents($file, $text);
        $s = "drawtext=fontfile='".$this->esc($font)."':textfile='".$this->esc($file)."':expansion=none:fontsize={$size}:fontcolor={$color}:line_spacing=12:{$pos}";

        return $box ? $s.":box=1:boxcolor={$box}:boxborderw={$pad}" : $s;
    }

    private function color(string $hex): string
    {
        return preg_match('/^#?([0-9a-fA-F]{6})$/', $hex, $m) ? '0x'.strtolower($m[1]) : '0xee4d2d';
    }

    private function pct(array $s): int
    {
        $p = (int) ($s['price'] ?? 0);
        $o = (int) ($s['original_price'] ?? 0);

        return $o > $p && $p > 0 ? (int) round(($o - $p) * 100 / $o) : 0;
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
