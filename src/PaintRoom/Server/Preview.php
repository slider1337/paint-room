<?php

declare(strict_types=1);

namespace PaintRoom\Server;

final readonly class Preview
{
    public function __construct(private Storage $storage) {}

    public function image(string $room): string
    {
        $cache = $this->storage->query('SELECT image FROM previews WHERE room=? AND (dirty=0 OR created>?)',[$room,time()-60])->fetchColumn();
        if (is_string($cache)) {
            return base64_decode($cache);
        }
        $image = self::render($this->storage->picture($room));
        $this->storage->query('INSERT OR REPLACE INTO previews(room,created,image) VALUES(?,?,?)',[$room,time(),base64_encode($image)]);
        return $image;
    }

    /** @param iterable<string> $frames */
    public static function render(iterable $frames): string
    {
        $lines = [];
        foreach ($frames as $frame) {
            /** @var array{data:array{positionStart:array{x:float,y:float},positionEnd:array{x:float,y:float},type:string,color:string,width?:int,account?:int,gesture?:string,text?:string,shape?:string}} $event */
            $event = json_decode($frame,true,flags: JSON_THROW_ON_ERROR);
            $s = $event['data'];
            $factor = isset($s['gesture']) ? 1 : 2;
            $x = $s['positionStart']['x']*$factor;
            $y = $s['positionStart']['y']*$factor;
            $u = $s['positionEnd']['x']*$factor;
            $v = $s['positionEnd']['y']*$factor;
            $key = isset($s['account'],$s['gesture']) ? $s['account'].':'.$s['gesture'] : 'old:'.count($lines);
            $width = $s['width'] ?? ($s['type']==='brush' ? 28 : 10);
            if ($s['type']==='eraser') {
                foreach ($lines as $id=>$segments) {
                    if (!str_starts_with($id,($s['account'] ?? -1).':')) {
                        continue;
                    }
                    foreach ($segments as [$a,$b,$c,$d,$w]) {
                        if (self::touches($x,$y,$u,$v,$a,$b,$c,$d,($w+$width)/2)) {
                            unset($lines[$id]);
                            break;
                        }
                    }
                }
                continue;
            }
            if ($s['type']==='brush' && isset($s['gesture'])) {
                $width *= 2;
            }
            $segments = $s['type']==='shape' ? self::shapeSegments($s['shape'] ?? 'rectangle',$x,$y,$u,$v) : [[$x,$y,$u,$v]];
            foreach ($segments as $segment) {
                $lines[$key][] = [...$segment,$width,$s['color'],$s['type'],$s['text'] ?? ''];
            }
        }
        $fixedViewport = false;
        $minX = $minY = INF;
        $maxX = $maxY = -INF;
        foreach ($lines as $segments) {
            foreach ($segments as [$x,$y,$u,$v,,,$type]) {
                $fixedViewport = $fixedViewport || $type === 'fill' || $type === 'text';
                $minX = min($minX,$x,$u);
                $minY = min($minY,$y,$v);
                $maxX = max($maxX,$x,$u);
                $maxY = max($maxY,$y,$v);
            }
        }
        $canvas = imagecreatetruecolor(640,400);
        if ($canvas === false) {
            throw new \RuntimeException('Vorschau konnte nicht erstellt werden.');
        }
        imagefill($canvas,0,0,0xfffdf8);
        if ($lines !== []) {
            $scale = min(640/($maxX-$minX+64),400/($maxY-$minY+64));
            $centerX = ($minX+$maxX)/2;
            $centerY = ($minY+$maxY)/2;
            if ($fixedViewport) {
                $scale=0.4;
                $centerX=800;
                $centerY=500;
            }
            foreach ($lines as $segments) {
                foreach ($segments as [$x,$y,$u,$v,$w,$hex,$type,$text]) {
                    $a = (int)round(320+($x-$centerX)*$scale);
                    $b = (int)round(200+($y-$centerY)*$scale);
                    $c = (int)round(320+($u-$centerX)*$scale);
                    $d = (int)round(200+($v-$centerY)*$scale);
                    $width = max(1,(int)round($w*$scale));
                    $color = (int)hexdec(ltrim($hex,'#'));
                    if ($type === 'fill') {
                        if ($a>=0 && $a<640 && $b>=0 && $b<400) {
                            imagefill($canvas,$a,$b,$color);
                        }
                        continue;
                    }
                    if ($type === 'text') {
                        $pixels = max(14,$w*4)*$scale;
                        $font = '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf';
                        imagettftext($canvas,$pixels*0.75,0,$a,$b+(int)round($pixels),$color,$font,$text);
                        continue;
                    }
                    imagesetthickness($canvas,$width);
                    imageline($canvas,$a,$b,$c,$d,$color);
                    imagefilledellipse($canvas,$a,$b,$width,$width,$color);
                    imagefilledellipse($canvas,$c,$d,$width,$width,$color);
                }
            }
        }
        ob_start();
        try {
            imagewebp($canvas,null,82);
            $image = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        if (!is_string($image) || $image==='') {
            throw new \RuntimeException('WebP-Vorschau konnte nicht gespeichert werden.');
        }
        return $image;
    }

    /** @return list<array{float,float,float,float}> */
    private static function shapeSegments(string $shape,float $x,float $y,float $u,float $v): array
    {
        $cx = ($x+$u)/2;
        if ($shape === 'triangle') {
            $top = min($y,$v);
            $base = max($y,$v);
            return [[$cx,$top,$u,$base],[$u,$base,$x,$base],[$x,$base,$cx,$top]];
        }
        if ($shape === 'ellipse' || $shape === 'circle') {
            $cy = ($y+$v)/2;
            $rx = abs($u-$x)/2;
            $ry = abs($v-$y)/2;
            if ($shape === 'circle') {
                $rx = $ry = min($rx,$ry);
            }
            $segments = [];
            $a = $cx+$rx;
            $b = $cy;
            for ($i=1; $i<=64; ++$i) {
                $angle = ($i%64)*M_PI/32;
                $c = $cx+$rx*cos($angle);
                $d = $cy+$ry*sin($angle);
                $segments[] = [$a,$b,$c,$d];
                $a = $c;
                $b = $d;
            }
            return $segments;
        }
        return [[$x,$y,$u,$y],[$u,$y,$u,$v],[$u,$v,$x,$v],[$x,$v,$x,$y]];
    }

    private static function touches(float $x,float $y,float $u,float $v,float $a,float $b,float $c,float $d,float $radius): bool
    {
        $side = static fn(float $px,float $py,float $qx,float $qy,float $rx,float $ry): float => ($qx-$px)*($ry-$py)-($qy-$py)*($rx-$px);
        if ($side($x,$y,$u,$v,$a,$b)*$side($x,$y,$u,$v,$c,$d)<0 && $side($a,$b,$c,$d,$x,$y)*$side($a,$b,$c,$d,$u,$v)<0) {
            return true;
        }
        foreach ([[$x,$y,$a,$b,$c,$d],[$u,$v,$a,$b,$c,$d],[$a,$b,$x,$y,$u,$v],[$c,$d,$x,$y,$u,$v]] as [$px,$py,$ax,$ay,$bx,$by]) {
            $dx=$bx-$ax;
            $dy=$by-$ay;
            $t=max(0,min(1,(($px-$ax)*$dx+($py-$ay)*$dy)/(($dx*$dx+$dy*$dy) ?: 1)));
            if (hypot($px-$ax-$t*$dx,$py-$ay-$t*$dy)<=$radius) {
                return true;
            }
        }
        return false;
    }
}
