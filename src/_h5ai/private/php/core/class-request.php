<?php

class Request {
    private $params;

    public function __construct($params, $body, $content_type = '') {
        $this->params = is_array($params) ? $params : [];

        if ($body !== '' && stripos($content_type, 'application/json') === 0) {
            try {
                $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
            } catch (JsonException $e) {
                Util::json_fail(Util::ERR_ILLIGAL_PARAM, 'request body is not valid JSON');
            }
            Util::json_fail(Util::ERR_ILLIGAL_PARAM, 'request body must be a JSON object', !is_array($data));
            $this->params = $data;
        }
    }

    public function query($keypath = '', $default = Util::NO_DEFAULT) {
        $value = Util::array_query($this->params, $keypath, Util::NO_DEFAULT);

        if ($value === Util::NO_DEFAULT) {
            Util::json_fail(Util::ERR_MISSING_PARAM, 'parameter \'' . $keypath . '\' is missing', $default === Util::NO_DEFAULT);
            return $default;
        }

        return $value;
    }

    public function query_boolean($keypath = '', $default = Util::NO_DEFAULT) {
        $value = $this->query($keypath, $default);
        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    public function query_string($keypath = '', $default = Util::NO_DEFAULT, $max_length = null) {
        $value = $this->query($keypath, $default);
        Util::json_fail(Util::ERR_ILLIGAL_PARAM, 'parameter \'' . $keypath . '\' is not a string', !is_string($value));
        Util::json_fail(
            Util::ERR_ILLIGAL_PARAM,
            'parameter \'' . $keypath . '\' is too long',
            $max_length !== null && strlen($value) > $max_length
        );
        return $value;
    }

    public function query_numeric($keypath = '', $default = Util::NO_DEFAULT) {
        $value = $this->query($keypath, $default);
        Util::json_fail(Util::ERR_ILLIGAL_PARAM, 'parameter \'' . $keypath . '\' is not numeric', !is_numeric($value));
        return intval($value, 10);
    }

    public function query_array($keypath = '', $default = Util::NO_DEFAULT, $max_items = null) {
        $value = $this->query($keypath, $default);
        Util::json_fail(Util::ERR_ILLIGAL_PARAM, 'parameter \'' . $keypath . '\' is no array', !is_array($value));
        Util::json_fail(
            Util::ERR_ILLIGAL_PARAM,
            'parameter \'' . $keypath . '\' has too many items',
            $max_items !== null && count($value) > $max_items
        );
        return $value;
    }
}
