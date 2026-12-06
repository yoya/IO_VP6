IO_VP6
======

Japanese version: [README.md](README.md)

A PHP library for parsing VP6 (On2 VP6, the codec used for video in FLV and SWF and in EA games) frames and the EA VP6 container. It requires IO_Bit.
For a VP6 frame it reads and prints the key frame header (quantizer, sub version, number of macroblock rows and columns and so on) up to the initial value of the range decoder. Decoding with the range decoder beyond that, and decoding the picture, are not implemented yet.
build() writes a frame back from the header values it read (other bytes are written as they are). It is an unfinished prototype.
Not limited in use, free to copy and modify under the MIT license.
Please contact me if it does not work in your environment or if you want new features.

# License

MIT License

# Install

```
% composer require yoya/io_vp6
```

Run the samples at the top of the project where you installed it with Composer (IO_Bit is loaded from `vendor/autoload.php` in the current directory).

# Usage

- vp6dump.php (dumps the headers)

A file with a single VP6 frame:

```
% php vendor/yoya/io_vp6/sample/vp6dump.php -f frame.vp6
--- EA container
--- VP6 code
[0]
frameType:0 quantizer:60 separated_coeff:0
sub_version:8 filter_header:3 interlace:0
rows:2 cols:3 disp_rows:2 disp_cols:3
range_decoder (code_word:0xabcdef)
```

An EA VP6 container (starting with `MVhd` or `AVP6`) is split into chunks, its headers are printed, and each video frame is parsed as VP6.

```
% php vendor/yoya/io_vp6/sample/vp6dump.php -f ea.vp6
--- EA container
## name:MVhd len:24
MVhd: width:32 height:24 numFrames:1 largest:0 rate=30/1
## name:MV0K len:9
--- VP6 code
[0]
frameType:0 quantizer:60 separated_coeff:0
(omit)
```

`-f -` reads from standard input.
With `-h`, the bytes of each EA chunk (8-byte header and data) and the header bytes read from each frame are shown as hex dumps (the offsets of a frame dump are from the start of the frame).

- vp6rebuild.php (rebuild from the parsed structure)

```
% php vendor/yoya/io_vp6/sample/vp6rebuild.php -f input.vp6 > output.vp6
```

- Using it from PHP (takes the video frames out of an EA container and prints their headers)

```php
<?php
require 'vendor/autoload.php';

$ea = new IO_VP6_EA();
$ea->parse(file_get_contents('ea.vp6'));
foreach ($ea->getFrames() as $frame) {
    $vp6 = new IO_VP6();
    $vp6->parse($frame['Data']);  // prints the header to standard output
}
```

# Design

| Class | Role |
|---|---|
| `IO_VP6` | One VP6 frame. `parse()` reads and prints the header. `build()`, `dump()` |
| `IO_VP6_RangeCoder` | The range decoder. For now it only reads the initial value (`code_word`, 24 bits) |
| `IO_VP6_EA` | The EA VP6 container. `is_ea()`, `parse()`, `build()`, `dump()`, `getFrames()` |
| `IO_Bit` (separate package) | Byte and bit level reading |

- `IO_VP6::parse()` prints the values to standard output as it reads, and keeps them in properties of the same names (`frameType`, `quantizer`, `separated_coeff`, `sub_version`, `filter_header`, `interlace`, `coeff_offset`, `rows`, `cols`, `disp_rows`, `disp_cols`, `code_word`). Values not read are null.
  `dump()` prints the header bytes read as a hex dump with `-h` (`$opts['hexdump']`), and does nothing otherwise.
- `IO_VP6::build()` writes the header values under the same conditions as `parse()` reads them, then the rest of the frame as it was read, and returns the bytes.
  Without changes, the output is the same bytes as the frame read. It throws when `parse()` ended with an exception or a needed value is null.
  - From the first byte it reads the frame type (`frameType`, 0 is a key frame), the quantizer and `separated_coeff`.
  - For a key frame it then reads the sub version, `filter_header`, the interlace flag, the coefficient offset (`coeff_offset`) when present, the number of macroblock rows and columns and of displayed rows and columns, and the initial value of the range decoder.
  - When the sub version is greater than 8, when the frame is interlaced, or when the number of rows or columns is 0, it prints a message to STDERR and stops reading (no exception is thrown).
  - Truncated data gives an IO_Bit_Exception.
- `IO_VP6_EA` reads the data as a sequence of chunks, each with a 4-byte name and a 4-byte size (little endian, including the 8-byte header).
  - `is_ea()` checks whether the first 4 bytes are `MVhd` or `AVP6`.
  - `chunks` holds pairs of `name` and `data`.
  - `dump()` prints the contents of `MVhd` and `AVhd` (width, height, number of frames, largest chunk size, frame rate). It throws an Exception when the codec is not `vp60`. With `-h` (`$opts['hexdump']`) it also prints the bytes of each chunk.
  - `build()` writes the chunks with their sizes recomputed from the data and the bytes after the last chunk as they are, and returns the bytes. Frame data is written as `data` of `chunks`.
    It throws when `parse()` stopped on a too long chunk or a chunk size was less than 8.
  - `getFrames()` returns an array of the video frames (`MV0K`, `MV0F`), each with its contents in `Data`.
  - `IO/VP6/EA.php` does not load IO_Bit by itself. Use the Composer autoloader, or load `IO/VP6.php` first.

# Known limitations

- There is no decoding with the range decoder (macroblocks, motion vectors, DCT coefficients) and no picture decoding.
- For frames other than key frames, only the values of the first byte are printed.
- Alpha channel frames of the EA container (`AV0K`, `AV0F`) are not returned by `getFrames()`.
- In the EA container, chunks with a size smaller than 8 are not handled correctly.

# Test

```
% php -d include_path=.:../IO_Bit tests/run.php
```

IO_Bit is loaded from `vendor/` (after composer install) or include_path.

# Reference

- https://wiki.multimedia.cx/index.php/On2_VP6
- https://wiki.multimedia.cx/index.php/Electronic_Arts_VP6

# More detail

- https://github.com/yoya/IO_VP6/wiki

## Where IO_Bit is used

`IO_Bit` is used to read the bit fields of a frame and values such as the initial value of the range decoder.
When running without Composer, add the directories where the libraries are placed to PHP's `include_path`.

[IO_Bit Wiki](https://github.com/yoya/IO_Bit/wiki)
