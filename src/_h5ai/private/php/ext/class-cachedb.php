<?php

class CacheDB {
    /* Wrapper around SQLite3 DB to cache failed archive file parsing attempts. */
    private $setup;
    private $conn;
    private $sel_stmt;
    private $ins_stmt;
    private $version;

    public function __construct($setup) {
        $this->setup = $setup;
        $this->create($setup->get('CACHE_PRV_PATH') . '/thumbs_cache.db');
        $this->setup_version();
    }

    public function __destruct() {
        if (isset($this->conn)) {
            $this->conn->close();
        }
    }

    public function create($path) {
        if (!extension_loaded('sqlite3')) {
            // error_log("H5AI warning: sqlite3 module not found.");
            $this->conn = null;
            return;
        }
        if (file_exists($path)) {
            $this->conn = new SQLite3($path, SQLITE3_OPEN_READWRITE);
            $this->conn->busyTimeout(1000);
            @chmod($path, 0600);
            return;
        }
        $db = new SQLite3($path, SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE);
        $db->busyTimeout(1000);

        // Record handled file types.
        $db->exec('CREATE TABLE types
 (id INTEGER NOT NULL PRIMARY KEY AUTOINCREMENT,
 type TEXT UNIQUE);');

        $type_stmt = $db->prepare('INSERT OR IGNORE INTO types VALUES (NULL, :type);');
        foreach(Thumb::HANDLED_TYPES as $key => $array) {
            foreach($array as $type) {
                $type_stmt->bindValue(':type', $type, SQLITE3_TEXT);
                $type_stmt->execute();
                $type_stmt->reset();
            }
        }

        /* Record files that either caused a problem while trying to generate
        thumbnails, or whose actual type got misdetected from their filename. */
        $db->exec('CREATE TABLE archives
 (hashedp TEXT NOT NULL UNIQUE PRIMARY KEY,
 typeid INTEGER,
 error INTEGER,
 ver INTEGER,
 tstamp INTEGER,
 FOREIGN KEY(typeid) REFERENCES types(id)) WITHOUT ROWID;');

        $this->conn = $db;
        @chmod($path, 0600);
    }

    public function insert($hash, $type, $error = null) {
        if (!$this->conn) {
            return;
        }
        if (!isset($this->ins_stmt)) {
            // Cache this statement for reuse.
            $this->ins_stmt = $this->conn->prepare(
'INSERT OR REPLACE INTO archives VALUES (:id, :typeid, :err, :ver, :time);');
        }
        $stmt = $this->ins_stmt;
        $stmt->reset();

        $stmt->bindValue(':id', $hash, SQLITE3_TEXT);

        $type_select = $this->conn->prepare('SELECT id FROM types WHERE type = :type;');
        $type_select->bindValue(':type', $type, SQLITE3_TEXT);
        $type_result = $type_select->execute();
        $type_row = $type_result ? $type_result->fetchArray(SQLITE3_NUM) : false;
        $typeid = $type_row ? $type_row[0] : null;
        if (!$typeid) {
            // New type, then get back its index from the types table.
            $type_insert = $this->conn->prepare('INSERT INTO types VALUES (NULL, :type);');
            $type_insert->bindValue(':type', $type, SQLITE3_TEXT);
            $type_insert->execute();
            $typeid = $this->conn->lastInsertRowID();
        }
        $stmt->bindValue(':typeid', $typeid, SQLITE3_INTEGER);
        $stmt->bindValue(':err', $error, SQLITE3_INTEGER);
        $stmt->bindValue(':ver', $this->version, SQLITE3_INTEGER);
        $stmt->bindvalue(':time', time(), SQLITE3_INTEGER);
        $stmt->execute();
    }

    public function select($hash) {
        if (!$this->conn) {
            return [];
        }
        if (!isset($this->sel_stmt)) {
            // Cache this statement for reuse, might speed things up.
            $this->sel_stmt = $this->conn->prepare(
                'SELECT archives.ver, archives.tstamp, types.type
 FROM archives, types
 WHERE hashedp = :id
 and archives.typeid = types.id;');
        }
        $stmt = $this->sel_stmt;
        $stmt->reset();

        $stmt->bindValue(':id', $hash, SQLITE3_TEXT);
        $res = $stmt->execute();

        $row = $res->fetchArray(SQLITE3_ASSOC);
        $res->finalize();

        if ($row) {
            return $row;
        }
        return null;
    }

    public function obsolete_entry($row, $mtime) {
        return ($mtime > $row['tstamp']) || ($this->version !== $row['ver']);
    }

    public function setup_version() {
        /* Returns an integer representing the available file handlers
           at the time of failure. */
        $hash = 0;
        $hash |= $this->setup->get('HAS_PHP_ZIP') ? 0b0001 : 0;
        $hash |= $this->setup->get('HAS_PHP_RAR') ? 0b0010 : 0;
        $hash |= $this->setup->get('HAS_PHP_FILEINFO') ? 0b0100 : 0;
        $hash |= ($this->setup->get('HAS_CMD_FFMPEG')
               || $this->setup->get('HAS_CMD_AVCONV')) ? 0b1000 : 0;
        $hash |= ($this->setup->get('HAS_CMD_GM')
               || $this->setup->get('HAS_CMD_CONVERT')) ? 0b10000 : 0;
        $this->version = $hash;
        return $hash;
    }
}
