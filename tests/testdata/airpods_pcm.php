<?php
declare(strict_types=1);

/** A synthetic, mono 16 kHz signed PCM16 WAV used only by opt-in live smoke checks. */
function airpodsSyntheticPCM(string $path): string
{
    $wave = file_get_contents($path);
    if ($wave === false || substr($wave, 0, 4) !== 'RIFF' || substr($wave, 8, 4) !== 'WAVE') { throw new RuntimeException('expected a PCM WAV'); }
    $format = null; $pcm = '';
    for ($offset = 12; $offset + 8 <= strlen($wave);) {
        $id = substr($wave, $offset, 4);
        $size = unpack('V', $wave, $offset + 4)[1];
        $offset += 8;
        if ($offset + $size > strlen($wave)) { throw new RuntimeException('truncated WAV'); }
        if ($id === 'fmt ' && $size >= 16) { $format = unpack('vtag/vchannels/Vrate/VbyteRate/valign/vbits', $wave, $offset); }
        if ($id === 'data') { $pcm = substr($wave, $offset, $size); }
        $offset += $size + ($size & 1);
    }
    if ($format === null || [$format['tag'], $format['channels'], $format['rate'], $format['bits']] !== [1, 1, 16000, 16] || $pcm === '') {
        throw new RuntimeException('expected mono PCM16 16 kHz');
    }
    return $pcm;
}
