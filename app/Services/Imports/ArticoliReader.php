<?php

namespace App\Services\Imports;

use App\Services\Commerce\WarehouseProduct;
use Illuminate\Validation\ValidationException;
use ZipArchive;

final class ArticoliReader {
    public const MAX_ROWS = 100000;
    private function fail(string $message): never { throw ValidationException::withMessages(['file'=>$message]); }

    /** Strict verified format: one exact DAT entry, fixed 100-byte ASCII records, CRLF. Never extract to disk. */
    public function read(string $path): \Generator {
        if (!class_exists(ZipArchive::class)) $this->fail('ZIP support is unavailable; contact the administrator.');
        $zip=new ZipArchive();
        if ($zip->open($path, ZipArchive::CHECKCONS)!==true) $this->fail('Upload a valid Articoli ZIP archive.');
        $stream=null;
        try {
            if ($zip->numFiles!==1 || $zip->getNameIndex(0)!=='Articoli.dat') $this->fail('The ZIP must contain only Articoli.dat at its root.');
            $stat=$zip->statIndex(0);
            if (!$stat || $stat['size']<204 || $stat['size']>102*(self::MAX_ROWS+1) || $stat['size']%102!==0 ||
                $stat['comp_size']<1 || $stat['size']>200*$stat['comp_size'] || !in_array($stat['comp_method'],[ZipArchive::CM_STORE,ZipArchive::CM_DEFLATE],true) ||
                ($stat['encryption_method']??0)!==0) $this->fail('Unsupported ZIP size, compression or record length.');
            if ($zip->getExternalAttributesIndex(0,$opsys,$attrs) && $opsys===ZipArchive::OPSYS_UNIX && (($attrs>>16)&0170000)!==0 && (($attrs>>16)&0170000)!==0100000) $this->fail('Archive entry must be a regular DAT file.');
            $stream=$zip->getStream('Articoli.dat');
            if (!$stream) $this->fail('Cannot read the DAT file.');
            $hash=hash_init('sha256'); $crc=hash_init('crc32b'); $row=0; $bytes=0;
            while (($line=fgets($stream,103))!==false) {
                ++$row; $bytes+=strlen($line);
                if (strlen($line)!==102 || substr($line,-2)!=="\r\n" || !preg_match('/^[\x20-\x7E]{100}\r\n$/D',$line)) $this->fail("Record $row must contain exactly 100 ASCII bytes followed by CRLF.");
                hash_update($hash,$line); hash_update($crc,$line); $raw=substr($line,0,100);
                if ($row===1) {
                    if (!preg_match('/^0{19} {33}(\d{4})\/(\d{2})\/(\d{2}) {37}\.$/D',$raw,$date) ||
                        !checkdate((int)$date[2],(int)$date[3],(int)$date[1])) $this->fail('Invalid Articoli header or catalogue date.');
                    yield 1=>['source_date'=>$date[1].'-'.$date[2].'-'.$date[3]];
                    continue;
                }
                if ($row>self::MAX_ROWS+1) $this->fail('Too many catalogue records.');
                $d=['flag'=>$raw[0],'model'=>trim(substr($raw,1,8)),'size_code'=>trim(substr($raw,9,4)),'color'=>trim(substr($raw,13,6)),
                    'barcode'=>substr($raw,19,13),'model_description'=>trim(substr($raw,32,13)), 'source_group'=>trim(substr($raw,45,7)),
                    'colour_description'=>trim(substr($raw,52,15)),'calibre_raw'=>substr($raw,67,2),'bridge_raw'=>substr($raw,69,2),
                    'temple_raw'=>substr($raw,71,3),'classification_flags'=>substr($raw,74,3),'brand_code'=>trim(substr($raw,77,6)),
                    'price_a_raw'=>substr($raw,83,8),'price_b_raw'=>substr($raw,91,8),'source_key'=>substr($raw,0,19)];
                if ($raw[99]!=='.' || $d['model']==='' || $d['source_group']==='' || !preg_match('/^\d{13}$/D',$d['barcode']) ||
                    !WarehouseProduct::validGtin($d['barcode']) || !preg_match('/^\d{8}$/D',$d['price_a_raw']) || !preg_match('/^\d{8}$/D',$d['price_b_raw'])) {
                    $this->fail("Record $row has an invalid item identity, EAN, price field or terminator.");
                }
                $d['frame_size']=$this->dimension($d['calibre_raw']); $d['bridge_size']=$this->dimension($d['bridge_raw']); $d['temple_length']=$this->dimension($d['temple_raw']);
                yield $row=>$d;
            }
            if ($bytes!==$stat['size'] || $row<2 || hash_final($crc)!==sprintf('%08x',$stat['crc'])) $this->fail('DAT archive integrity check failed.');
            return hash_final($hash);
        } finally { if (is_resource($stream)) fclose($stream); $zip->close(); }
    }
    private function dimension(string $raw): ?string {
        $raw=trim($raw); return ctype_digit($raw) && (int)$raw>0 ? (string)(int)$raw : null;
    }
}
