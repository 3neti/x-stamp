<?php

declare(strict_types=1);

namespace LBHurtado\XStamp;

use GdImage;
use InvalidArgumentException;
use RuntimeException;

final class Renderer
{
    /** @param array<string, string> $slots @param array<string, string> $images @return list<array<string, mixed>> */
    public function layout(Design $design, array $slots = [], array $images = []): array
    {
        $layers = [];
        foreach ($design->document['layers'] as $layer) {
            if ($layer['type'] === 'image' && isset($layer['slot'])) {
                $contents = $images[$layer['slot']] ?? null;
                if ($contents === null) {
                    continue;
                }
                $this->validateImage($contents);
                $layers[] = [...$layer, 'contents' => $contents];

                continue;
            }
            if ($layer['type'] !== 'text') {
                $layers[] = $layer;

                continue;
            }
            $text = isset($layer['slot']) ? ($slots[$layer['slot']] ?? '') : ($layer['text'] ?? '');
            if (! is_string($text) || mb_strlen($text) > 4096 || preg_match('//u', $text) !== 1) {
                throw new InvalidArgumentException('Stamp slot values must be bounded UTF-8 strings.');
            }
            $size = $layer['size'] ?? 24;
            $lineHeight = $size * 1.4;
            $limit = min($layer['max_lines'] ?? 2, max(1, (int) floor($layer['height'] / $lineHeight)));
            $lines = [];
            $line = '';
            foreach (preg_split('/\R/u', trim($text)) as $paragraph) {
                $line = '';
                foreach (preg_split('/\s+/u', trim($paragraph), -1, PREG_SPLIT_NO_EMPTY) as $word) {
                    $next = $line === '' ? $word : $line.' '.$word;
                    if ($this->textWidth($design, $next, $size) > $layer['width'] && $line !== '') {
                        $lines[] = $line;
                        $line = $word;
                    } else {
                        $line = $next;
                    }
                    if ($this->textWidth($design, $line, $size) > $layer['width']) {
                        while ($line !== '' && $this->textWidth($design, $line.'…', $size) > $layer['width']) {
                            $line = mb_substr($line, 0, -1);
                        }
                        $line .= '…';
                    }
                }
                if ($line !== '' || $paragraph !== '') {
                    $lines[] = $line;
                }
            }
            if (count($lines) > $limit) {
                $lines = array_slice($lines, 0, $limit);
                $last = array_pop($lines);
                while ($last !== '' && $this->textWidth($design, $last.'…', $size) > $layer['width']) {
                    $space = mb_strrpos($last, ' ');
                    $last = $space === false ? mb_substr($last, 0, -1) : mb_substr($last, 0, $space);
                }
                $lines[] = $last.'…';
            }
            foreach ($lines as $index => $value) {
                $layers[] = [...$layer, 'text' => $value, 'size' => $size, 'baseline' => $layer['y'] + $size + $index * $lineHeight];
            }
        }

        return $layers;
    }

    /**
     * Returns only the immutable layers belonging to the design itself.
     * Runtime slot content and images are deliberately omitted.
     *
     * @return list<array<string, mixed>>
     */
    public function staticArtworkLayout(Design $design): array
    {
        return $this->layout($design->withLayers($this->staticArtworkLayers($design)));
    }

    /** @param array<string, string> $slots @param array<string, string> $images */
    public function svg(Design $design, array $slots = [], array $images = [], bool $background = true): string
    {
        $doc = $design->document;
        $font = base64_encode(file_get_contents($design->asset($doc['font'])));
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="'.$doc['width'].'" height="'.$doc['height'].'" viewBox="0 0 '.$doc['width'].' '.$doc['height'].'" role="img"><title>'.$this->escape($doc['name']).'</title><defs><style>@font-face{font-family:Stamp;src:url(data:font/ttf;base64,'.$font.')}text{font-family:Stamp}</style></defs>'.($background ? '<rect width="100%" height="100%" fill="'.$doc['background'].'"/>' : '');
        foreach ($this->layout($design, $slots, $images) as $layer) {
            $x = $layer['x'];
            $y = $layer['y'];
            $w = $layer['width'];
            $h = $layer['height'];
            $color = $layer['color'];
            $node = match ($layer['type']) {
                'rectangle' => '<rect x="'.$x.'" y="'.$y.'" width="'.$w.'" height="'.$h.'" rx="'.($layer['radius'] ?? 0).'" fill="'.$color.'"/>',
                'circle' => '<ellipse cx="'.($x + $w / 2).'" cy="'.($y + $h / 2).'" rx="'.($w / 2).'" ry="'.($h / 2).'" fill="'.$color.'"/>',
                'line' => '<line x1="'.$x.'" y1="'.$y.'" x2="'.($x + $w).'" y2="'.($y + $h).'" stroke="'.$color.'"/>',
                'text' => '<text x="'.$x.'" y="'.$layer['baseline'].'" font-size="'.$layer['size'].'" fill="'.$color.'">'.$this->escape($layer['text']).'</text>',
                'image' => '<image x="'.$x.'" y="'.$y.'" width="'.$w.'" height="'.$h.'" preserveAspectRatio="'.match ($layer['fit'] ?? 'stretch') {
                    'cover' => match ($layer['anchor'] ?? 'center') {
                        'top' => 'xMidYMin slice', 'bottom' => 'xMidYMax slice', default => 'xMidYMid slice'
                    }, 'contain' => 'xMidYMid meet', default => 'none'
                }.'" href="'.$this->imageData($design, $layer).'"/>',
            };
            $svg .= '<g opacity="'.($layer['opacity'] ?? 1).'">'.$node.'</g>';
        }

        return $svg.'</svg>';
    }

    public function staticArtworkSvg(Design $design): string
    {
        return $this->svg($design->withLayers($this->staticArtworkLayers($design)));
    }

    /** @param array<string, string> $slots @param array<string, string> $images */
    public function html(Design $design, array $slots = [], array $images = []): string
    {
        return '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta http-equiv="Content-Security-Policy" content="default-src &apos;none&apos;; img-src data:; font-src data:; style-src &apos;unsafe-inline&apos;; base-uri &apos;none&apos;; form-action &apos;none&apos;"><style>html,body{margin:0;background:'.$design->document['background'].';color-scheme:only light}*,*::before,*::after{animation:none!important;transition:none!important;caret-color:transparent!important}svg{display:block;width:100%;height:auto}</style></head><body>'.$this->svg($design, $slots, $images).'</body></html>';
    }

    /**
     * The application must sanitize artwork HTML and inline all assets before calling this method.
     *
     * @param  array<string, string>  $slots  @param array<string, string> $images
     */
    public function artworkHtml(Design $design, string $artwork, array $slots = [], array $images = []): string
    {
        $frame = $design->withLayers(array_values(array_filter($design->document['layers'], static fn (array $layer): bool => ! ($layer['type'] === 'image' && isset($layer['asset'])))));
        $html = $this->html($frame, $slots, $images);
        $svg = $this->svg($frame, $slots, $images);
        $overlay = $this->svg($frame, $slots, $images, false);
        $width = $design->document['width'];
        $height = $design->document['height'];
        $styles = '<style>body{width:'.$width.'px;height:'.$height.'px;overflow:hidden}.stamp-artwork,.stamp-frame{position:absolute;inset:0;overflow:hidden}.stamp-artwork{display:flex;align-items:center}.stamp-artwork>div{width:100%}.stamp-artwork img{display:block;width:100%!important;height:'.$height.'px!important;object-fit:cover}.stamp-frame{pointer-events:none}.relative{position:relative}.absolute{position:absolute}.inset-0{inset:0}.flex{display:flex}.items-center{align-items:center}.justify-end{justify-content:flex-end}.text-center{text-align:center}.text-white{color:white}.mx-auto{margin-left:auto;margin-right:auto}.overflow-hidden{overflow:hidden}.bg-black{background:black}.font-serif{font-family:Georgia,serif}.font-normal{font-weight:400}.italic{font-style:italic}.text-xs{font-size:12px}.text-lg{font-size:18px}.text-2xl{font-size:24px}.mb-3{margin-bottom:12px}.mb-8{margin-bottom:32px}.tracking-wide{letter-spacing:.025em}.tracking-widest{letter-spacing:.1em}.sm\\:text-4xl{font-size:36px}.sm\\:text-2xl{font-size:24px}.sm\\:text-sm{font-size:14px}h2,p{margin-top:0}</style>';

        return str_replace('</head>', $styles.'</head>', str_replace($svg, '<div class="stamp-artwork">'.$artwork.'</div><div class="stamp-frame">'.$overlay.'</div>', $html));
    }

    /** @param array<string, string> $slots @param array<string, string> $images */
    public function png(Design $design, array $slots = [], array $images = []): string
    {
        $doc = $design->document;
        $image = imagecreatetruecolor($doc['width'], $doc['height']);
        if (! $image instanceof GdImage) {
            throw new RuntimeException('Cannot allocate Stamp canvas.');
        }
        imagefill($image, 0, 0, $this->color($image, $doc['background']));
        foreach ($this->layout($design, $slots, $images) as $layer) {
            $x = (int) $layer['x'];
            $y = (int) $layer['y'];
            $w = (int) $layer['width'];
            $h = (int) $layer['height'];
            $color = $this->color($image, $layer['color']);
            $underlay = null;
            if (($layer['opacity'] ?? 1) < 1) {
                $underlay = imagecreatetruecolor($w + 1, $h + 1);
                imagecopy($underlay, $image, 0, 0, $x, $y, $w + 1, $h + 1);
            }
            switch ($layer['type']) {
                case 'rectangle':
                    $radius = (int) min($layer['radius'] ?? 0, $w / 2, $h / 2);
                    imagefilledrectangle($image, $x + $radius, $y, $x + $w - $radius, $y + $h, $color);
                    imagefilledrectangle($image, $x, $y + $radius, $x + $w, $y + $h - $radius, $color);
                    if ($radius > 0) {
                        foreach ([[$x + $radius, $y + $radius], [$x + $w - $radius, $y + $radius], [$x + $radius, $y + $h - $radius], [$x + $w - $radius, $y + $h - $radius]] as [$cx,$cy]) {
                            imagefilledellipse($image, $cx, $cy, 2 * $radius, 2 * $radius, $color);
                        }
                    }
                    break;
                case 'circle': imagefilledellipse($image, (int) ($x + $w / 2), (int) ($y + $h / 2), $w, $h, $color);
                    break;
                case 'line': imageline($image, $x, $y, $x + $w, $y + $h, $color);
                    break;
                case 'text': imagettftext($image, $layer['size'] * 0.75, 0, $x, (int) $layer['baseline'], $color, $design->asset($doc['font']), $layer['text']);
                    break;
                case 'image':
                    $artwork = imagecreatefromstring($layer['contents'] ?? file_get_contents($design->asset($layer['asset'])));
                    if (! $artwork instanceof GdImage) {
                        throw new RuntimeException('Cannot decode Stamp artwork.');
                    }
                    $sourceWidth = imagesx($artwork);
                    $sourceHeight = imagesy($artwork);
                    $sourceX = 0;
                    $sourceY = 0;
                    if (($layer['fit'] ?? 'stretch') === 'cover') {
                        $scale = max($w / $sourceWidth, $h / $sourceHeight);
                        $cropWidth = max(1, (int) round($w / $scale));
                        $cropHeight = max(1, (int) round($h / $scale));
                        $sourceX = (int) floor(($sourceWidth - $cropWidth) / 2);
                        $sourceY = match ($layer['anchor'] ?? 'center') {
                            'top' => 0,
                            'bottom' => $sourceHeight - $cropHeight,
                            default => (int) floor(($sourceHeight - $cropHeight) / 2),
                        };
                        $sourceWidth = $cropWidth;
                        $sourceHeight = $cropHeight;
                    }
                    if (($layer['fit'] ?? 'stretch') === 'contain') {
                        $scale = min($w / $sourceWidth, $h / $sourceHeight);
                        $targetWidth = max(1, (int) round($sourceWidth * $scale));
                        $targetHeight = max(1, (int) round($sourceHeight * $scale));
                        $x += (int) floor(($w - $targetWidth) / 2);
                        $y += (int) floor(($h - $targetHeight) / 2);
                        $w = $targetWidth;
                        $h = $targetHeight;
                    }
                    imagecopyresampled($image, $artwork, $x, $y, $sourceX, $sourceY, $w, $h, $sourceWidth, $sourceHeight);
                    imagedestroy($artwork);
                    break;
            }
            if ($underlay instanceof GdImage) {
                imagecopymerge($image, $underlay, (int) $layer['x'], (int) $layer['y'], 0, 0, (int) $layer['width'] + 1, (int) $layer['height'] + 1, (int) round(100 * (1 - $layer['opacity'])));
                imagedestroy($underlay);
            }
        }
        ob_start();
        imagepng($image);
        $contents = ob_get_clean();
        imagedestroy($image);

        return $contents ?: throw new RuntimeException('Cannot encode Stamp image.');
    }

    public function staticArtworkPng(Design $design): string
    {
        return $this->png($design->withLayers($this->staticArtworkLayers($design)));
    }

    /** @return list<array<string, mixed>> */
    private function staticArtworkLayers(Design $design): array
    {
        return array_values(array_filter(
            $design->document['layers'],
            static fn (array $layer): bool => ! array_key_exists('slot', $layer),
        ));
    }

    private function textWidth(Design $design, string $text, float $size): float
    {
        $box = imagettfbbox($size * 0.75, 0, $design->asset($design->document['font']), $text);

        return abs($box[2] - $box[0]);
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    /** @param array<string, mixed> $layer */
    private function imageData(Design $design, array $layer): string
    {
        $contents = $layer['contents'] ?? file_get_contents($design->asset($layer['asset']));
        $info = getimagesizefromstring($contents);

        return 'data:'.image_type_to_mime_type($info[2]).';base64,'.base64_encode($contents);
    }

    private function validateImage(mixed $contents): void
    {
        if (! is_string($contents) || $contents === '' || strlen($contents) > 2000000) {
            throw new InvalidArgumentException('Runtime Stamp images must be bounded image bytes.');
        }
        $supportedSignature = str_starts_with($contents, "\x89PNG\r\n\x1a\n")
            || str_starts_with($contents, "\xff\xd8\xff")
            || (str_starts_with($contents, 'RIFF') && substr($contents, 8, 4) === 'WEBP');
        if (! $supportedSignature) {
            throw new InvalidArgumentException('Runtime Stamp images must be PNG, JPEG, or WebP bytes.');
        }
        $info = @getimagesizefromstring($contents);
        if ($info === false || ! in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP], true) || $info[0] * $info[1] > 16000000) {
            throw new InvalidArgumentException('Runtime Stamp images must be bounded PNG, JPEG, or WebP images.');
        }
        $image = @imagecreatefromstring($contents);
        if (! $image instanceof GdImage) {
            throw new InvalidArgumentException('Cannot decode runtime Stamp image.');
        }
        imagedestroy($image);
    }

    private function color(GdImage $image, string $hex): int
    {
        return imagecolorallocate($image, hexdec(substr($hex, 1, 2)), hexdec(substr($hex, 3, 2)), hexdec(substr($hex, 5, 2)));
    }
}
