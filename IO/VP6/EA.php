<?php

class IO_VP6_EA {
    var $eaData;
    var $has_alpha = false;
    var $chunks;
    var $_chunkRanges = [];  // [offset, length] of each chunk (8-byte header + data)
    var $_trailing = "";     // bytes after the last chunk (shorter than a chunk header)
    var $_buildError = null; // why build() cannot reproduce the parsed input
    static function is_ea($eaData) {  // four cc check
        $fourcc = substr($eaData, 0, 4);
        if (($fourcc == "MVhd") || ($fourcc == "AVP6")) {
            return true;
        }
        return false;
    }
    function parse($eaData) {
        $this->eaData = $eaData;
        $this->has_alpha = false;
        $bit = new IO_Bit();
        $bit->input($eaData);
        $chunks = [];
        $this->_chunkRanges = [];
        $this->_trailing = "";
        $this->_buildError = null;
        while ($bit->hasNextData(8)) {
            list($offset, $dummy) = $bit->getOffset();
            $chunk = $this->parseChunk($bit);
            if ($chunk === false) {
                if (! is_null($this->_buildError)) {
                    break;
                }
                echo "Error: failed to parse chunk";
                $this->_buildError = "parse stopped at chunk ".count($chunks).": too long chunk size";
                break;
            }
            list($nextOffset, $dummy) = $bit->getOffset();
            $this->_chunkRanges []= [$offset, $nextOffset - $offset];
            if ($chunk["name"] === "AVP6") {
                $this->has_alpha = true;
            }
            $chunks []= $chunk;
        }
        if (is_null($this->_buildError)) {
            list($offset, $dummy) = $bit->getOffset();
            $this->_trailing = (string) substr($eaData, $offset);
        }
        $this->chunks = $chunks;
        return true;
    }

    function parseChunk($bit) {
        $name = $bit->getData(4);
        $size = $bit->getUI32LE();
        if ($size < 8) {
            $this->_buildError = "chunk size:$size is less than the chunk header size 8";
            return false;
        }
        if (! $bit->hasNextData($size - 8)) {
            echo "Error: too long chunk size\n";
            return false;
        }
        $data = $bit->getData($size - 8);
        return ["name" => $name, "data" => $data];
    }
    // chunk sizes are recomputed from the data, the bytes after the last chunk are kept
    function build($opts = []) {
        if (! is_null($this->_buildError)) {
            throw new Exception("build: ".$this->_buildError);
        }
        $writer = new IO_Bit();
        foreach ($this->chunks as $idx => $chunk) {
            if (strlen($chunk["name"]) !== 4) {
                throw new Exception("build: chunk $idx: name must be 4 bytes");
            }
            $writer->putData($chunk["name"]);
            $writer->putUI32LE(8 + strlen($chunk["data"]));
            $writer->putData($chunk["data"]);
        }
        $writer->putData($this->_trailing);
        return $writer->output();
    }
    function dump($opts = []) {
        $hexdump = is_array($opts) && (! empty($opts['hexdump']));
        if ($hexdump) {
            $bitio = new IO_Bit();
            $bitio->input($this->eaData);
        }
        foreach ($this->chunks as $idx => $chunk) {
            $name = $chunk["name"];
            $dataLen = strlen($chunk["data"]);
            echo "## name:$name len:$dataLen\n";
            switch ($name) {
            case  "MVhd":
            case  "AVhd":
                $dataBit = new IO_Bit();
                $dataBit->input($chunk["data"]);
                $codec = $dataBit->getData(4);
                if ($codec !== "vp60") {
                    throw new Exception("codec:$codec != vp60");
                }
                $width =  $dataBit->getUI16LE();
                $height =  $dataBit->getUI16LE();
                $numFrames =  $dataBit->getUI32LE();
                $largestChunkSize=  $dataBit->getUI32LE();
                // frame rate = rate / scale (ffmpeg: time_base = scale / rate)
                $rate = $dataBit->getUI32LE();
                $scale = $dataBit->getUI32LE();
                echo "$name: width:$width height:$height numFrames:$numFrames largest:$largestChunkSize rate=$rate/$scale\n";
                break;
            }
            if ($hexdump && isset($this->_chunkRanges[$idx])) {
                list($offset, $length) = $this->_chunkRanges[$idx];
                $bitio->hexdump($offset, $length);
            }
        }
    }
    function getFrames($alpha = false) {
        $frames = [];
        $types = $alpha ? ["AV0K", "AV0F"] : ["MV0K", "MV0F"];
        foreach ($this->chunks as $chunk) {
            if (in_array($chunk["name"], $types, true)) {
                $frames []= ["Data" => $chunk["data"]];
            }
        }
        return $frames;
    }
}
