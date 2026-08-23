<?php

class Thumb {
    const FFMPEG_CMDV = ['ffmpeg', '-v', 'warning', '-nostdin', '-y', '-hide_banner', '-ss', '[H5AI_DUR]', '-i', '[H5AI_SRC]', '-an', '-vframes', '1', '-f', 'image2', '-'];
    const FFPROBE_CMDV = ['ffprobe', '-v', 'warning', '-show_entries', 'format=duration', '-of', 'default=noprint_wrappers=1:nokey=1', '[H5AI_SRC]'];
    const AVCONV_CMDV = ['avconv', '-v', 'warning', '-nostdin', '-y', '-hide_banner', '-ss', '[H5AI_DUR]', '-i', '[H5AI_SRC]', '-an', '-vframes', '1', '-f', 'image2', '-'];
    const AVPROBE_CMDV = ['avprobe', '-v', 'warning', '-show_entries', 'format=duration', '-of', 'default=noprint_wrappers=1:nokey=1', '[H5AI_SRC]'];
    const CONVERT_CMDV = ['convert', '-density', '200', '-quality', '100', '-strip', '[H5AI_SRC][0]', 'WEBP:-'];
    const GM_CONVERT_CMDV = ['gm', 'convert', '-density', '200', '-quality', '100', '-strip', '[H5AI_SRC][0]', 'WEBP:-'];
    const THUMB_CACHE = 'thumbs';
    const IMG_EXT = ['jpg', 'jpe', 'jpeg', 'jp2', 'jpx', 'tiff', 'webp', 'ico', 'png', 'bmp', 'gif'];

    // 'file' has to be the last key tested during fallback logic.
    public const HANDLED_TYPES = array(
        'img' => ['img', 'img-bmp', 'img-jpg', 'img-gif', 'img-png', 'img-raw', 'img-tiff', 'img-svg', 'img-webp'],
        'mov' => ['vid-mp4', 'vid-webm', 'vid-rm', 'vid-mpg', 'vid-avi', 'vid-mkv', 'vid-mov'],
        'doc' => ['x-ps', 'x-pdf'],
        'swf' => ['vid-swf', 'vid-flv'],
        'ar-zip' => ['ar', 'ar-zip', 'ar-cbr'],
        'ar-rar' => ['ar-rar'],
        'file' => ['file']
    );

    private $context;
    private $setup;
    private $thumbs_path;
    private $thumbs_href;
    private $image;
    private $attempt;
    private $db;
    private $source_path;
    private $mtime;
    private $type;
    private $source_hash;
    private $thumb_path;
    private $thumb_href;
    private $capture_data;
    private $duration;
    private $width;
    private $height;

    public function __construct($context, $source_path, $type, $db) {
        $this->context = $context;
        $this->setup = $context->get_setup();
        $this->db = $db;
        $this->thumbs_path = $this->setup->get('CACHE_PUB_PATH') . '/' . self::THUMB_CACHE;
        $this->thumbs_href = $this->setup->get('CACHE_PUB_HREF') . self::THUMB_CACHE;
        $this->source_path = $source_path;
        $this->mtime = @filemtime($this->source_path);
        $known_types = array_merge(...array_values(self::HANDLED_TYPES));
        $this->type = new FileType($context, in_array($type, $known_types, true) ? $type : 'file');
        $this->source_hash = sha1($source_path);
        $this->capture_data = false;
        $this->thumb_path = null;
        $this->thumb_href = null;
        $this->image = null;
        $this->attempt = 0;
        $this->duration = null;
        $this->width = 0;
        $this->height = 0;

        if (!is_dir($this->thumbs_path)) {
            @mkdir($this->thumbs_path, 0755, true);
        }
    }

    public function __destruct(){
        if ($this->image !== null) {
            unset($this->image);
        }
    }

    public function get_type() {
        return $this->type ?? null; // Assuming $type is a property of the class.
    }
    
    // Check /_thumb/, if present, for a custom thumbnail for the current folder.
    private function check_custom_thumb($source_path) {
        $supported_formats = ['png', 'jpg', 'jpeg', 'webp'];

        if (is_dir($source_path)) {
            $thumb_dir = $source_path . '/_thumb';
            if (is_dir($thumb_dir)) {
                $files = @scandir($thumb_dir);
                if ($files) {
                    foreach ($files as $file) {
                        $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
                        $custom_path = $thumb_dir . '/' . $file;
                        if (in_array($extension, $supported_formats, true)
                            && $this->context->is_safe_thumbnail_source($custom_path)) {
                            return $custom_path;
                        }
                    }
                }
            }
        } else {
            $fileparts = pathinfo($source_path);
            foreach ($supported_formats as $format) {
                $custom_path = $fileparts['dirname'] . '/_thumb/' . $fileparts['filename'] . '.' . $format;
                if ($this->context->is_safe_thumbnail_source($custom_path)) {
                    return $custom_path;
                }
            }
        }
        return null;
    }

    public function thumb($width, $height) {
        $source_allowed = is_dir($this->source_path)
            ? $this->context->is_managed_path($this->source_path)
            : $this->context->is_managed_file_path($this->source_path);
        if (!$source_allowed
            || Util::starts_with($this->source_path,
                $this->setup->get('CACHE_PUB_PATH'))) {
            return null;
        }

        $width = max(1, min(1000, (int)$width));
        $height = max(1, min(1000, (int)$height));

        $is_directory = is_dir($this->source_path);
        $custom_thumb_source_path = $this->check_custom_thumb($this->source_path);

        if ($custom_thumb_source_path) {
            $this->source_path = $custom_thumb_source_path;
            $this->mtime = @filemtime($this->source_path);
            $this->source_hash = sha1($this->source_path);
            $this->type = new FileType($this->context, 'img');
        } else if ($is_directory) {
            return null;
        }

        $max_source_bytes = max(1, (int)$this->context->query_option('thumbnails.maxSourceBytes', 1073741824));
        $source_size = @filesize($this->source_path);
        if ($source_size === false || $source_size > $max_source_bytes) {
            return null;
        }
        $name = 'thumb-' . $this->source_hash . '-' . $width . 'x' . $height . '.webp';
        $this->thumb_path = $this->thumbs_path . '/' . $name;
        $this->thumb_href = $this->thumbs_href . '/' . $name;

        if (file_exists($this->thumb_path)
            && $this->mtime <= filemtime($this->thumb_path)) {
            $row = $this->db->select($this->source_hash);
            if ($row) {
                // Notify the client that their type detection was wrong.
                $this->type->name = $row['type'];
            }
            return $this->thumb_href;
        }

        $row = $this->db->select($this->source_hash);
        if ($row && !$this->db->obsolete_entry($row, $this->mtime)) {
            // We have a cached handled failure, skip it.
            return null;
        }

        if ($this->image !== null) {
            // Reuse capture data still in memory.
            return $this->thumb_href($width, $height);
        }

        $handler = self::type_to_handler($this->type->name);
        if ($this->setup->get('HAS_PHP_FILEINFO')) {
            $detected_type = $this->type->mime_to_type(Util::get_mimetype($this->source_path));
            $detected_handler = self::type_to_handler($detected_type);
            if ($detected_handler !== 'file') {
                $this->type->name = $detected_type;
                $handler = $detected_handler;
            }
        }
        $handlers = self::get_handlers_array($handler);
        $thumb_href = null;

        /* Hopefully, the first type is the right one, but in the off chance
           that it is not, we'll shift to test the subsequent ones. */
        foreach($handlers as $handler) {
            if (!$this->capture($handler)) {
                if ($this->type->name === 'file') {
                    break;  // We have tried as a file but failed, give up.
                }
                continue;
            }
            $thumb_href = $this->thumb_href($width, $height);
            if (!is_null($thumb_href)) {
                if ($this->type->was_wrong()) {
                    // No error, but type was wrong so cache it.
                    $this->db->insert($this->source_hash, $this->type->name);
                }
                return $thumb_href;
            } else if (!$this->type->was_wrong()) {
                // Correct file type, but no thumb nor error.
                break;
            }
        }
        return $thumb_href;
    }

    private function thumb_href($width, $height) {
        if (!isset($this->image)) {
            return null;
        }
        $this->image->thumb($width, $height);
        $this->image->save_dest_webp($this->thumb_path, 80);

        if (!is_null($this->thumb_path) && file_exists($this->thumb_path)) {
            // Cache it for further requests
            return $this->thumb_href;
        }
        unset($this->image);
        $this->image = null;
        return null;
    }

    private function capture($handler) {
        if ($this->attempt >= count(array_keys(self::HANDLED_TYPES))) {
            return false;
        }
        ++$this->attempt;
        if ($handler === 'file') {
            if ($this->setup->get('HAS_PHP_FILEINFO')) {
                // Map to types available from types.json.
                $type = $this->type->mime_to_type(
                    Util::get_mimetype($this->source_path));
                $handler = self::type_to_handler($type);

                // Util::log("Fileinfo: $this->source_path $this->source_hash detected as $type, handler: $handler");
                $this->type->name = $type;
                // $this->db->insert($this->source_hash, $type, null);

                if ($handler === 'file') {
                    return false;  // Giving up
                }
                return $this->capture($handler);
            }
            else {
                $this->type->name = 'file';
                return false;
            }
        }
        else if ($handler === 'img') {
            if ($this->setup->get('HAS_PHP_EXIF')) {
                $exiftype = exif_imagetype($this->source_path);
                if (!$exiftype) {
                    return $this->capture('file');
                }
                //       IMAGETYPE_SWF      IMAGETYPE_SWC
                else if ($exiftype === 4 || $exiftype === 13) {
                    $this->type->name = 'vid-swf';
                    return $this->capture('swf');
                }
            }
            $success = $this->do_capture_img($this->source_path);
            return $success ? $success : $this->capture('file');
        }
        else if ($handler === 'mov') {
            if ($this->setup->get('HAS_CMD_FFMPEG')) {
                $probe_cmd = self::FFPROBE_CMDV;
                $conv_cmd = self::FFMPEG_CMDV;
            } else if ($this->setup->get('HAS_CMD_AVCONV')) {
                $probe_cmd = self::AVPROBE_CMDV;
                $conv_cmd = self::AVCONV_CMDV;
            } else {
                return false;
            }
            try {
                $timestamp = $this->compute_duration($probe_cmd, $this->source_path);
                return $this->do_capture($conv_cmd, $timestamp);
            } catch (Exception $e) {
                return $this->capture('file');
            }
        }
        else if ($handler === 'swf'){
            if ($this->setup->get('HAS_CMD_FFMPEG')) {
                $probe_cmd = self::FFPROBE_CMDV;
                $conv_cmd = self::FFMPEG_CMDV;
            } else if ($this->setup->get('HAS_CMD_AVCONV')) {
                $probe_cmd = self::AVPROBE_CMDV;
                $conv_cmd = self::AVCONV_CMDV;
            } else {
                return false;
            }
            try {
                $timestamp = $this->compute_duration($probe_cmd, $this->source_path);
                // Swap SRC and DUR
                $conv_cmd[6] = '-i';
                $conv_cmd[7] = '[H5AI_SRC]';
                $conv_cmd[8] = '-ss';
                $conv_cmd[9] = '[H5AI_DUR]';
                return $this->do_capture($conv_cmd, $timestamp);
            } catch (Exception $e) {
                return $this->capture('file');
            }
        }
        else if ($handler === 'doc') {
            try {
                if ($this->setup->get('HAS_CMD_GM')) {
                    return $this->do_capture(self::GM_CONVERT_CMDV);
                } else if ($this->setup->get('HAS_CMD_CONVERT')) {
                    return $this->do_capture(self::CONVERT_CMDV);
                } else {
                    return false;
                }
            } catch (Exception $e) {
                return $this->capture('file');
            }
        }
        else if (strpos($handler, 'ar') !== false) {
            try {
                return $this->do_capture_archive($this->source_path, $handler);
            } catch (UnhandledArchive $e) {
                Util::log("Unhandled $this->source_path: ". $e->getMessage());
                // Cache this failure result to avoid scanning the file again in the future.
                $this->db->insert($this->source_hash, $this->type->name, $e->getCode());
                // Stop trying to guess the type
                return true;
            } catch (WrongType $e) {
                // Util::log("WrongType for $this->source_path: ". $e->getMessage());
                return $this->capture('file');
            } catch (Exception $e) {
                // Probably shouldn't cache these errors, they might be temporary only.
                Util::log(
                    "Unhandled exception while reading archive $this->source_path of type $handler: ". $e->getMessage());
            }
        }
        return false;
    }

    public function do_capture_archive($path, $type) {
        $extracted = $this->extract_from_archive($type);
        if (!$extracted) {
            throw new UnhandledArchive("No file found in archive.", 1);
        }
        $success = $this->do_capture_img($extracted);
        if (!$success){
            throw new UnhandledArchive(
                "Failed processing selected thumbnail candidate from archive.", 2);
        }
        return $success;
    }

    public function extract_from_archive($type) {
        /* Write one file from the archive into memory. */
        $max_entry_bytes = max(1, (int)$this->context->query_option('thumbnails.maxArchiveEntryBytes', 67108864));
        $max_archive_entries = max(1, (int)$this->context->query_option('thumbnails.maxArchiveEntries', 10000));
        if (($type === "ar-zip") && ($this->setup->get('HAS_PHP_ZIP'))) {
            $za = new ZipArchive();
            $err = $za->open($this->source_path, ZipArchive::RDONLY);
            $extracted = false;
            if ($err === true) { // No Error
                for($i = 0; $i < min($za->numFiles, $max_archive_entries); $i++) {
                    $entry = $za->getNameIndex($i);
                    if (substr($entry, -1, 1) == '/') {
                        // is directory
                        continue;
                    }
                    // Deduce type from file extension
                    $stat = $za->statIndex($i);
                    $label =  $stat['name'];
                    $tmp = explode(".", $label);
                    $ext = strtolower(end($tmp));
                    if (!empty($ext)
                        && in_array($ext, self::IMG_EXT, true)
                        && isset($stat['size']) && $stat['size'] <= $max_entry_bytes) {
                        $stream = $za->getStream($entry);
                        if ($stream === false) {
                            continue;
                        }
                        $extracted = fopen(
                            "php://temp/maxmemory:". 2 * 1024 * 1024, 'r+');
                        $copied = stream_copy_to_stream($stream, $extracted, $max_entry_bytes + 1);
                        fclose($stream);
                        if ($copied === false || $copied > $max_entry_bytes) {
                            fclose($extracted);
                            $extracted = false;
                            continue;
                        }
                        break;
                    }
                }
                $za->close();
                return $extracted;
            } else if ($err === ZipArchive::ER_NOZIP) {
                throw new WrongType("Not a zip file", $err);
            } else {
                // Despite these errors, we can probably try again later.
                throw new Exception("Unhandled Zip error code: $err", 5);
            }
        }
        if (($type === "ar-rar") && ($this->setup->get('HAS_PHP_RAR'))) {
            $rar = RarArchive::open($this->source_path);
            if (!$rar) {
                /* Give up entirely, we won't detect file type.
                This module does not detect if the type is incorrect. */
                throw new UnhandledArchive("Error opening rar archive", 4);
            }
            $extracted = false;
            $entries = $rar->getEntries();
            if (!is_array($entries) || count($entries) > $max_archive_entries) {
                $rar->close();
                throw new UnhandledArchive("Archive contains too many entries", 6);
            }
            // TODO instead of sorting full entry paths, perhaps sort labels only?
            sort($entries, SORT_NATURAL);
            foreach ($entries as $entry) {
                if ($entry->isDirectory()) continue;
                $label = $entry->getName();
                $tmp = explode(".", $label);
                $ext = strtolower(end($tmp));
                $unpacked_size = method_exists($entry, 'getUnpackedSize') ? $entry->getUnpackedSize() : null;
                if (!empty($ext) && in_array($ext, self::IMG_EXT, true)
                    && ($unpacked_size === null || $unpacked_size <= $max_entry_bytes)) {
                    $stream = $entry->getStream();
                    if ($stream !== false) {
                        $extracted = fopen(
                            "php://temp/maxmemory:". 2 * 1024 * 1024, 'r+');
                        $copied = stream_copy_to_stream($stream, $extracted, $max_entry_bytes + 1);
                        fclose($stream);
                        if ($copied === false || $copied > $max_entry_bytes) {
                            fclose($extracted);
                            $extracted = false;
                            continue;
                        }
                        break;
                    }
                }
            }
            $rar->close();
            return $extracted;
        }
        throw new UnhandledArchive("No handler for archive of type $type.", 2);
    }

    public function do_capture_img($source) {
        $max_pixels = max(1, (int)$this->context->query_option('thumbnails.maxPixels', 40000000));
        $max_image_bytes = max(1, (int)$this->context->query_option('thumbnails.maxImageBytes', 67108864));
        if (is_string($source)) {
            $source_size = @filesize($source);
            if ($source_size === false || $source_size > $max_image_bytes) {
                return false;
            }
        }
        $image = new Image($source, $max_pixels, $max_image_bytes);

        $capture_data = fopen("php://temp/maxmemory:". 2 * 1024 * 1024, 'r+');

        $et = false;
        if ($this->setup->get('HAS_PHP_EXIF')
            && $this->context->query_option('thumbnails.exif', false) === true) {
            $et = @exif_thumbnail($source);
        }
        if($et !== false) {
            rewind($capture_data);
            fwrite($capture_data, $et);

            $is_valid = $image->set_source_data($capture_data);
            $image->normalize_exif_orientation($source);
        } else if (is_resource($source)) {
            // we assume this is a valid image resource
            $is_valid = $image->set_source_data($source);
            fclose($source);
        } else {
            // source is a path string
            $input_file = @fopen($source, 'rb');
            if ($input_file === false) {
                fclose($capture_data);
                return false;
            }
            $copied = stream_copy_to_stream($input_file, $capture_data, $max_image_bytes + 1);
            fclose($input_file);
            if ($copied === false || $copied > $max_image_bytes) {
                fclose($capture_data);
                return false;
            }
            $is_valid = $image->set_source_data($capture_data);
        }
        fclose($capture_data);

        if (!$is_valid) {
            unset($image);
            return false;
        }
        if ($this->image === null) {
            $this->image = $image;
        }
        return true;
    }

    public function do_capture($cmdv, $timestamp = null) {
        if (is_null($timestamp)){
            foreach ($cmdv as &$arg) {
                $arg = str_replace('[H5AI_SRC]', $this->source_path, $arg);
            }
        } else {
            foreach ($cmdv as &$arg) {
                $arg = str_replace(
                    ['[H5AI_SRC]', '[H5AI_DUR]'],
                    [$this->source_path, $timestamp],
                    $arg
                );
            }
        }
        $max_pixels = max(1, (int)$this->context->query_option('thumbnails.maxPixels', 40000000));
        $max_image_bytes = max(1, (int)$this->context->query_option('thumbnails.maxImageBytes', 67108864));
        $image = new Image($this->source_path, $max_pixels, $max_image_bytes);

        // Allocate 2MiB, write it to /tmp if bigger
        $capture_data = fopen("php://temp/maxmemory:". 2 * 1024 * 1024, 'r+');

        $error = null;
        $timeout = max(1, (int)$this->context->query_option('thumbnails.processTimeout', 30));
        $exit = Util::proc_open_cmdv($cmdv, $capture_data, $error, $timeout, $max_image_bytes + 1);

        rewind($capture_data);
        if ($exit !== 0) {
            fclose($capture_data);
            throw new Exception($error);
        }
        $success = $image->set_source_data($capture_data);
        fclose($capture_data);
        if (!$success) {
            return false;
        }
        if ($this->image === null) {
            $this->image = $image;
        }
        return true;
    }

    private function compute_duration($cmdv, $source_path) {
        foreach ($cmdv as &$arg) {
            $arg = str_replace('[H5AI_SRC]', $source_path, $arg);
        }
        $output = null;
        $error = null;
        $timeout = max(1, (int)$this->context->query_option('thumbnails.processTimeout', 30));
        $exit = Util::proc_open_cmdv($cmdv, $output, $error, $timeout);
        if (empty($output) || !is_numeric($output) || is_infinite((float)$output)) {
            if (!empty($error) && strpos($error, 'misdetection possible') !== false) {
                throw new Exception($error);
            }
            return '0.1';
        }
        // Seek at user-defined percentage of the total video duration
        $duration = floatval($output); // Assign the output value to $duration
        return strval(
            round(
            ($duration *
            floatval($this->context->query_option('thumbnails.seek', 50)) / 100),
            1, PHP_ROUND_HALF_UP)
        );
    }

    public static function get_handlers_array($handler) {
        return array_key_exists($handler, self::HANDLED_TYPES) ? [$handler] : ['file'];
    }

    public static function type_to_handler($type) {
        foreach(array_keys(self::HANDLED_TYPES) as $key) {
            if (array_search($type,
                    self::HANDLED_TYPES[$key]) !== false) {
                return $key;
            }
        }
        return 'file';
    }
}

class Image {
    private $source_file;
    private $source;
    private $width;
    private $height;
    private $dest;
    private $max_pixels;
    private $max_bytes;

    public function __construct($filename = null, $max_pixels = 40000000, $max_bytes = 67108864) {
        $this->source_file = null;
        $this->source = null;
        $this->width = null;
        $this->height = null;

        $this->dest = null;
        $this->max_pixels = $max_pixels;
        $this->max_bytes = $max_bytes;

        $this->source_file = $filename;
    }

    public function __destruct() {
        $this->release_source();
        $this->release_dest();
    }

    public function set_source_data($fp) {
        $this->release_dest();

        rewind($fp);
        $data = stream_get_contents($fp, $this->max_bytes + 1);
        if ($data === false || strlen($data) > $this->max_bytes) {
            return false;
        }
        $dimensions = @getimagesizefromstring($data);
        if (!is_array($dimensions) || empty($dimensions[0]) || empty($dimensions[1])
            || ($dimensions[0] * $dimensions[1]) > $this->max_pixels) {
            return false;
        }
        try {
            $this->source = @imagecreatefromstring($data);
        } catch (Throwable $e) {
            $this->source = null;
            return false;
        }
        if (!$this->source) {
            $this->source = null;
            return false;
        }
        $this->width = imagesx($this->source);
        $this->height = imagesy($this->source);

        if (!$this->width || !$this->height || ($this->width * $this->height) > $this->max_pixels) {
            $this->release_source();
            $this->source_file = null;
            $this->width = null;
            $this->height = null;
            return false;
        }
        return true;
    }

    public function save_dest_webp($filename, $quality = 80) {
        if (!is_null($this->dest)) {
            @imagewebp($this->dest, $filename, $quality);
            @chmod($filename, 0644);
        }
    }

    public function release_dest() {
        if (!is_null($this->dest)) {
            @imagedestroy($this->dest);
            $this->dest = null;
        }
    }

    public function release_source() {
        if (!is_null($this->source)) {
            @imagedestroy($this->source);
            $this->source_file = null;
            $this->source = null;
            $this->width = null;
            $this->height = null;
        }
    }

    public function thumb($width, $height) {
        if (is_null($this->source)) {
            return;
        }

        $src_r = 1.0 * $this->width / $this->height;

        if ($height == 0) {
            if ($src_r >= 1) {
                $height = 1.0 * $width / $src_r;
            } else {
                $height = $width;
                $width = 1.0 * $height * $src_r;
            }
            if ($width > $this->width) {
                $width = $this->width;
                $height = $this->height;
            }
        }

        $ratio = 1.0 * $width / $height;

        if ($src_r <= $ratio) {
            $src_w = $this->width;
            $src_h = $src_w / $ratio;
            $src_x = 0;
        } else {
            $src_h = $this->height;
            $src_w = $src_h * $ratio;
            $src_x = 0.5 * ($this->width - $src_w);
        }

        $width = intval($width);
        $height = intval($height);
        $src_x = intval($src_x);
        $src_w = intval($src_w);
        $src_h = intval($src_h);

        $this->dest = imagecreatetruecolor($width, $height);
        $icol = imagecolorallocate($this->dest, 255, 255, 255);
        imagefill($this->dest, 0, 0, $icol);
        imagecopyresampled($this->dest, $this->source, 0, 0, $src_x, 0, $width, $height, $src_w, $src_h);
    }

    public function rotate($angle) {
        if (is_null($this->source) || ($angle !== 90 && $angle !== 180 && $angle !== 270)) {
            return;
        }

        $this->source = imagerotate($this->source, $angle, 0);
        if ( $angle === 90 || $angle === 270 ) {
            list($this->width, $this->height) = [$this->height, $this->width];
        }
    }

    public function normalize_exif_orientation($exif_source_file = null) {
        if (is_null($this->source) || !function_exists('exif_read_data')) {
            return;
        }

        if ($exif_source_file === null) {
            $exif_source_file = $this->source_file;
        }

        $exif = @exif_read_data($exif_source_file);
        switch (@$exif['Orientation']) {
            case 3:
                $this->rotate(180);
                break;
            case 6:
                $this->rotate(270);
                break;
            case 8:
                $this->rotate(90);
                break;
        }
    }
}

class FileType {
    private $name;
    private $name_changed;
    private $context;

    public function __construct($context, $name = null) {
        // TODO parse file extension like the client does here.
        $this->name = $name;
        $this->context = $context;
        $this->name_changed = false;
    }

    public function __get($property) {
        if (property_exists($this, $property)) {
            return $this->$property;
        }
    }

    public function __set($property, $value) {
        if (property_exists($this, $property)) {
            $pv = $this->name; // value copy
            if ($value !== $this->$property) {
                $this->$property = $value;
                if ($this->name !== $pv) {
                    $this->name_changed = true;
                }
            }
        }
        return $this;
	}

	public function was_wrong() {
        // We assume that if is has changed, it must have been wrong at the beginning.
		return $this->name_changed;
    }

    public function mime_to_type($mime) {
        foreach($this->context->get_types() as $key => $values) {
            if (count($values) < 2) {
                // No mime found, only glob.
                continue;
            }
            foreach($values['mime'] as $test) {
                // TODO use a regex in types.json instead, for better precision.
                if (strpos($mime, $test) !== false) {
                    return $key;
                }
            }
        }
        return 'file';
    }
}

class UnhandledArchive extends Exception {}
class WrongType extends Exception {}
