<?php

/*
  IO_VP6 class
  (c) 2020/09/05 yoya@awm.jp
 */

if (is_readable('vendor/autoload.php')) {
    require 'vendor/autoload.php';
} else {
    require_once 'IO/Bit.php';
    require_once 'IO/VP6/RangeCoder.php';
}


class IO_VP6 {
    var $_vp6Data = null;
    // frame header values read by parse() (null: not read)
    var $frameType = null;
    var $quantizer = null;
    var $separated_coeff = null;
    var $sub_version = null;
    var $filter_header = null;
    var $interlace = null;
    var $coeff_offset = null;  // UI16BE value - 2
    var $rows = null;
    var $cols = null;
    var $disp_rows = null;
    var $disp_cols = null;
    var $code_word = null;     // range decoder initial value (24 bits)
    var $_headerBits = null;   // bits of the frame header read by parse() (null: parse did not finish)
    function parse($vp6Data, $opts = array()) {
        $this->_vp6Data = $vp6Data;
        foreach (array('frameType', 'quantizer', 'separated_coeff', 'sub_version', 'filter_header',
                       'interlace', 'coeff_offset', 'rows', 'cols', 'disp_rows', 'disp_cols',
                       'code_word', '_headerBits') as $name) {
            $this->$name = null;
        }
        $bit = new IO_Bit();
        $bit->input($vp6Data);
        $this->parseFrameHeader($bit);
        list($byte_offset, $bit_offset) = $bit->getOffset();
        $this->_headerBits = $byte_offset * 8 + $bit_offset;
    }
    function parseFrameHeader($bit) {
        $frameType       = $this->frameType       = $bit->getUIBit();
        $quantizer       = $this->quantizer       = $bit->getUIBits(6);
        $separated_coeff = $this->separated_coeff = $bit->getUIBit();
        echo "frameType:$frameType quantizer:$quantizer separated_coeff:$separated_coeff\n";
        if ($frameType == 0) {  // key frame
            $sub_version = $this->sub_version = $bit->getUIBits(5);  // format
            if ($sub_version > 8) {
                fprintf(STDERR, "sub_version:$sub_version > 8.\n");
                return ;
            }
            $filter_header = $this->filter_header = $bit->getUIBits(2);  // profile
            $interlace = $this->interlace = $bit->getUIBit();
            if ($interlace) {
                fprintf(STDERR, "interlace no support\n");
                return ;
            }
            echo "sub_version:$sub_version filter_header:$filter_header interlace:$interlace\n";
            if ($separated_coeff || (! $filter_header)) {
                $coeff_offset = $this->coeff_offset = $bit->getUI16BE() - 2;
                echo "coeff_offset:$coeff_offset\n";
            }
            $rows = $this->rows = $bit->getUI8();  // vfrags
            $cols = $this->cols = $bit->getUI8();  // hfrags
            $disp_rows = $this->disp_rows = $bit->getUI8();
            $disp_cols = $this->disp_cols = $bit->getUI8();
            echo "rows:$rows cols:$cols disp_rows:$disp_rows disp_cols:$disp_cols\n";
            if (($rows === 0) || ($cols === 0)) {
                fprintf(STDERR, "(rows:$rows === 0) || (cols:$cols === 0)\n");
                return ;
            }
            $rangeCoder = new IO_VP6_RangeCoder();
            $code_word = $this->code_word = $rangeCoder->input($bit);
            printf("range_decoder (code_word:0x%06x)\n", $code_word);
        }
    }
    function dump($opts = array()) {
        if (is_array($opts) && (! empty($opts['hexdump'])) && (! is_null($this->_headerBits))) {
            $bit = new IO_Bit();
            $bit->input($this->_vp6Data);
            $bit->hexdump(0, (int) ceil($this->_headerBits / 8));
        }
    }
    // writes the frame header values under the same conditions as parse() reads them,
    // then the rest of the frame as it was read
    function build($opts = array()) {
        if ((! is_null($this->_vp6Data)) && is_null($this->_headerBits)) {
            throw new Exception("build: parse did not finish");
        }
        $writer = new IO_Bit();
        $this->buildField($writer, 'frameType', 1);
        $this->buildField($writer, 'quantizer', 6);
        $this->buildField($writer, 'separated_coeff', 1);
        do {
            if ($this->frameType != 0) {
                break;
            }
            $this->buildField($writer, 'sub_version', 5);
            if ($this->sub_version > 8) {
                break;
            }
            $this->buildField($writer, 'filter_header', 2);
            $this->buildField($writer, 'interlace', 1);
            if ($this->interlace) {
                break;
            }
            if ($this->separated_coeff || (! $this->filter_header)) {
                if (is_null($this->coeff_offset)) {
                    throw new Exception("build: coeff_offset is not set");
                }
                $writer->putUI16BE($this->coeff_offset + 2);
            }
            foreach (array('rows', 'cols', 'disp_rows', 'disp_cols') as $name) {
                $this->buildField($writer, $name, 8);
            }
            if (($this->rows == 0) || ($this->cols == 0)) {
                break;
            }
            $this->buildField($writer, 'code_word', 24);
        } while (false);
        if (! is_null($this->_vp6Data)) {
            $byte_offset = $this->_headerBits >> 3;
            $bit_offset = $this->_headerBits & 7;
            list($dummy, $writer_bit_offset) = $writer->getOffset();
            if ($writer_bit_offset !== $bit_offset) {
                throw new Exception("build: the header ends at a different bit position from the parsed one");
            }
            if ($bit_offset > 0) {  // the rest of the byte parse() stopped in
                $width = 8 - $bit_offset;
                $writer->putUIBits(ord($this->_vp6Data[$byte_offset]) & ((1 << $width) - 1), $width);
                $byte_offset++;
            }
            $writer->putData(substr($this->_vp6Data, $byte_offset));
        }
        return $writer->output();
    }
    function buildField($writer, $name, $width) {
        if (is_null($this->$name)) {
            throw new Exception("build: $name is not set");
        }
        $writer->putUIBits($this->$name, $width);
    }
}
