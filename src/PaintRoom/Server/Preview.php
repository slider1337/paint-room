<?php

declare(strict_types=1);

namespace PaintRoom\Server;

final readonly class Preview
{
    public function __construct(private Storage $storage) {}

    public function image(string $room): string
    {
        $cache = $this->storage->query('SELECT image FROM previews WHERE room=? AND created>?',[$room,time()-60])->fetchColumn();
        if (is_string($cache)) {
            return $cache;
        }
        $lines = [];
        foreach ($this->storage->picture($room) as $frame) {
            /** @var array{data:array{positionStart:array{x:float,y:float},positionEnd:array{x:float,y:float},type:string,color:string,width?:int,account?:int,gesture?:string}} $event */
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
            $segments = $s['type']==='shape' ? [[$x,$y,$u,$y],[$u,$y,$u,$v],[$u,$v,$x,$v],[$x,$v,$x,$y]] : [[$x,$y,$u,$v]];
            foreach ($segments as $segment) {
                $lines[$key][] = [...$segment,$width,htmlspecialchars($s['color'],ENT_QUOTES)];
            }
        }
        $xs = $ys = [];
        $body = '';
        foreach ($lines as $segments) {
            foreach ($segments as [$x,$y,$u,$v,$w,$color]) {
                array_push($xs,$x,$u);
                array_push($ys,$y,$v);
                $body .= "<path d='M$x $y L$u $v' stroke='$color' stroke-width='$w' stroke-linecap='round'/>";
            }
        }
        $box = '0 0 1600 1000';
        if ($xs !== [] && $ys !== []) {
            $box = implode(' ',[min($xs)-32,min($ys)-32,max($xs)-min($xs)+64,max($ys)-min($ys)+64]);
        }
        $image = "<svg xmlns='http://www.w3.org/2000/svg' width='640' height='400' viewBox='$box'>$body</svg>";
        $this->storage->query('INSERT OR REPLACE INTO previews VALUES(?,?,?)',[$room,time(),$image]);
        return $image;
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
