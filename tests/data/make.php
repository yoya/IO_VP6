<?php
/*
 * generator of the synthetic test data (VP6 frames, EA VP6 containers)
 * usage: php tests/data/make.php
 *   writes every file in tests/data/ (byte-identical on each run)
 * ref) https://wiki.multimedia.cx/index.php/On2_VP6
 *      https://wiki.multimedia.cx/index.php/Electronic_Arts_VP6
 */

$dir = dirname(__FILE__);

// VP6 frame header
// byte 0: frame type (1 bit, 0: key frame), quantizer (6 bits), separated_coeff (1 bit)
// key frame byte 1: sub_version (5 bits), filter_header (2 bits), interlace (1 bit)
//   [coeff_offset UI16BE (separated_coeff or filter_header == 0)]
//   rows, cols, disp_rows, disp_cols (UI8 each), range coder data
function keyframe($quantizer, $separated, $sub_version, $filter_header, $interlace, $coeff, $dims, $rest) {
    $data = chr(($quantizer << 1) | $separated).
        chr(($sub_version << 3) | ($filter_header << 1) | $interlace);
    if ($separated || ($filter_header === 0)) {
        $data .= pack('n', $coeff);
    }
    return $data.implode('', array_map('chr', $dims)).$rest;
}
function interframe($quantizer, $separated, $rest) {
    return chr(0x80 | ($quantizer << 1) | $separated).$rest;
}

// EA chunk: name (4 bytes), size (UI32LE, including the 8 byte header), data
function chunk($name, $data) {
    return $name.pack('V', 8 + strlen($data)).$data;
}
// MVhd / AVhd: codec, width, height (UI16LE), numFrames, largestChunkSize, rate, scale (UI32LE)
//   frame rate = rate / scale (ffmpeg reads them as time_base.den and time_base.num)
function vhd($name, $width, $height, $numFrames, $largest, $rate, $scale, $codec = "vp60") {
    return chunk($name, $codec.pack('v2V4', $width, $height, $numFrames, $largest, $rate, $scale));
}

$files = [];

// 320x240: 20x15 macroblocks
$key = keyframe(10, 0, 8, 3, 0, 0, [15, 20, 15, 20], "\x12\x34\x56\x78\x9a");
$files['key.vp6'] = $key;
// separated_coeff: coeff_offset follows (0x0010 - 2 = 14)
$files['key_coeff.vp6'] = keyframe(63, 1, 6, 3, 0, 0x10, [1, 1, 1, 1], "\xff\xff\xff");
// filter_header 0: coeff_offset follows (0x0102 - 2 = 256), sub_version 0, quantizer 0
$files['key_nofilter.vp6'] = keyframe(0, 0, 0, 0, 0, 0x102, [255, 255, 2, 1], "\x00\x00\x01");
$files['inter.vp6'] = interframe(33, 1, "\x00\x11\x22");
// rows 0: reported on STDERR
$files['key_zero.vp6'] = keyframe(10, 0, 8, 3, 0, 0, [0, 20, 0, 20], "\x12\x34\x56");
// cut in the range coder data (2 of 3 bytes)
$files['key_trunc.vp6'] = substr($key, 0, 2 + 4 + 2);

// EA container: header, key frame, inter frame, an unknown chunk, an empty chunk
$inter = interframe(10, 0, "\xaa\xbb");
$files['ea.vp6'] =
    vhd("MVhd", 320, 240, 2, 8 + strlen($key), 15, 1).
    chunk("MV0K", $key).
    chunk("MVxx", "unknown").
    chunk("MV0F", $inter).
    chunk("ZERO", "");
// EA container with alpha: AVP6 first, AVhd + AV0K (alpha frames are not returned by getFrames())
$alpha = keyframe(20, 0, 8, 3, 0, 0, [1, 2, 1, 2], "\xa1\xb2\xc3");
$files['ea_alpha.vp6'] =
    chunk("AVP6", "").
    vhd("MVhd", 32, 16, 1, 8 + strlen($alpha), 25, 2).
    vhd("AVhd", 32, 16, 1, 8 + strlen($alpha), 25, 2).
    chunk("MV0K", $alpha).
    chunk("AV0K", $alpha).
    "\x01\x02\x03";  // 3 trailing bytes (shorter than a chunk header) are ignored
// a chunk longer than the rest of the file: parse() stops there
$files['ea_toolong.vp6'] =
    vhd("MVhd", 16, 16, 1, 0, 30, 1).
    chunk("MV0K", $key).
    "MV0F".pack('V', 100)."\x00\x01";
// codec other than vp60: dump() throws
$files['ea_badcodec.vp6'] = vhd("MVhd", 16, 16, 1, 0, 30, 1, "vp61");

foreach ($files as $name => $data) {
    file_put_contents("$dir/$name", $data);
}
