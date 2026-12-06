IO_VP6
======

English version: [README.en.md](README.en.md)

VP6 (On2 VP6。FLV や SWF の動画、EA のゲームの動画で使われるコーデック) のフレームと、EA VP6 コンテナを解析する為の PHP ライブラリです。IO_Bit が必要です。
VP6 フレームはキーフレームのヘッダ (量子化値、サブバージョン、マクロブロックの縦横の数など) と範囲デコーダーの初期値までを読んで表示します。その先の範囲デコーダーによる復号と画像のデコードは未実装です。
読んだヘッダの値から組み立て直す build があります (それ以外のバイト列はそのまま書きます)。作りかけの試作です。
利用に制限はかけません。コピーも改変もご自由にどうぞ。MIT ライセンスにしました。
自分の環境だと動かないとか、機能が欲しいとかいった要望があれば連絡下さい。

# License

MIT License

# Install

```
% composer require yoya/io_vp6
```

サンプルは、Composer で入れたプロジェクトのトップで動かして下さい (IO_Bit をカレントディレクトリの `vendor/autoload.php` から読みます)。

# Usage

- vp6dump.php (ヘッダのダンプ)

VP6 フレーム 1 つだけのファイル:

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

EA VP6 コンテナ (先頭が `MVhd` か `AVP6`) は、チャンクに分けてヘッダを表示し、映像のフレームを 1 つずつ VP6 として解析します。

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

`-f -` で標準入力から読みます。
`-h` を付けると、EA コンテナの各チャンク (8 バイトのヘッダと中身) と、各フレームで読んだヘッダのバイト列を 16 進ダンプで表示します (フレームのダンプの位置はフレームの先頭からの位置です)。

- vp6rebuild.php (解釈した内容から組み立て直す)

```
% php vendor/yoya/io_vp6/sample/vp6rebuild.php -f input.vp6 > output.vp6
```

- PHP から使う例 (EA コンテナから映像のフレームを取り出してヘッダを表示する)

```php
<?php
require 'vendor/autoload.php';

$ea = new IO_VP6_EA();
$ea->parse(file_get_contents('ea.vp6'));
foreach ($ea->getFrames() as $frame) {
    $vp6 = new IO_VP6();
    $vp6->parse($frame['Data']);  // ヘッダを標準出力に表示する
}
```

# 設計概要

| クラス | 役割 |
|---|---|
| `IO_VP6` | VP6 フレーム 1 つ。`parse()` がヘッダを読んで表示する。`build()`, `dump()` |
| `IO_VP6_RangeCoder` | 範囲デコーダー。今は初期値 (`code_word`, 24 ビット) を読むだけ |
| `IO_VP6_EA` | EA VP6 コンテナ。`is_ea()`, `parse()`, `build()`, `dump()`, `getFrames()` |
| `IO_Bit` (別パッケージ) | バイト・ビット単位の読み込み |

- `IO_VP6::parse()` は読んだ値をその場で標準出力に表示し、同じ名前のプロパティ (`frameType`, `quantizer`, `separated_coeff`, `sub_version`, `filter_header`, `interlace`, `coeff_offset`, `rows`, `cols`, `disp_rows`, `disp_cols`, `code_word`) にも残します。読まなかった値は null です。
  `dump()` は `-h` (`$opts['hexdump']`) のときに読んだヘッダのバイト列を 16 進ダンプで表示し、それ以外は何もしません。
- `IO_VP6::build()` は、ヘッダの値を `parse()` が読むのと同じ条件で書き、そのあとにフレームの残りを読んだときのまま書いて、バイト列を返します。
  変更しなければ、読んだフレームと同じバイト列になります。`parse()` が例外で終わったとき、必要な値が null のときは例外を投げます。
  - 先頭 1 バイトからフレームの種類 (`frameType`、0 がキーフレーム)、量子化値、`separated_coeff` を読みます。
  - キーフレームでは、続けてサブバージョン、`filter_header`、インターレースのフラグ、必要なら係数の位置 (`coeff_offset`)、マクロブロックの縦横の数と表示の縦横の数、範囲デコーダーの初期値を読みます。
  - サブバージョンが 8 より大きいとき、インターレースのとき、縦横の数が 0 のときは、STDERR にメッセージを出して読むのをやめます (例外は投げません)。
  - データが途中で切れているときは IO_Bit_Exception です。
- `IO_VP6_EA` は、4 バイトの名前と 4 バイト (リトルエンディアン、ヘッダの 8 バイトを含む) のサイズのチャンクの並びとして読みます。
  - `is_ea()` は先頭 4 バイトが `MVhd` か `AVP6` かで判定します。
  - `chunks` に `name` と `data` の組を持ちます。
  - `dump()` は `MVhd` と `AVhd` の中身 (幅、高さ、フレーム数、最大チャンクサイズ、フレームレート) を表示します。コーデックが `vp60` でなければ Exception を投げます。`-h` (`$opts['hexdump']`) のときは各チャンクのバイト列も表示します。
  - `build()` はチャンクの並びを、サイズを中身から計算し直して書き、最後のチャンクの後ろのバイト列もそのまま書いて、バイト列を返します。フレームの中身は `chunks` の `data` のまま書きます。
    `parse()` が長すぎるチャンクで止まったとき、サイズが 8 より小さいチャンクがあったときは例外を投げます。
  - `getFrames()` は映像のフレーム (`MV0K`, `MV0F`) の中身を `Data` に入れた配列を返します。
  - `IO/VP6/EA.php` は自分では IO_Bit を読み込みません。Composer のオートロードを使うか、先に `IO/VP6.php` を読み込んで下さい。

# 既知の制限

- 範囲デコーダーによる復号 (マクロブロック、動きベクトル、DCT 係数) と画像のデコードはありません。
- キーフレーム以外は、先頭 1 バイトの値を表示するだけです。
- EA コンテナのアルファチャンネルのフレーム (`AV0K`, `AV0F`) は `getFrames()` で返しません。
- EA コンテナで、サイズが 8 より小さいチャンクは正しく扱えません。

# Test

```
% php -d include_path=.:../IO_Bit tests/run.php
```

IO_Bit は `vendor/` (composer install した場合) か include_path から読みます。

# Reference

- https://wiki.multimedia.cx/index.php/On2_VP6
- https://wiki.multimedia.cx/index.php/Electronic_Arts_VP6

# More detail

- https://github.com/yoya/IO_VP6/wiki

## IO_Bit の利用箇所

フレームのビットフィールドの読み取りと、範囲デコーダーの初期値などの読み取りに `IO_Bit` を使います。
Composer を使わずに実行する場合は、各ライブラリを置いたディレクトリを PHP の `include_path` に含めてください。

[IO_Bit Wiki](https://github.com/yoya/IO_Bit/wiki)
