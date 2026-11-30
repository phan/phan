<?php // phpcs:ignoreFile
/**
 * @see FunctionSignatureMap.php
 *
 * @phan-file-suppress PhanPluginMixedKeyNoKey
 */
return [
  'added' => [
      'array_all' => ['bool', 'array'=>'array', 'callback'=>'callable'],
      'array_any' => ['bool', 'array'=>'array', 'callback'=>'callable'],
      'array_find' => ['mixed', 'array'=>'array', 'callback'=>'callable'],
      'array_find_key' => ['mixed', 'array'=>'array', 'callback'=>'callable'],
      'bcceil' => ['string', 'num'=>'string'],
      'bcdivmod' => ['array{0:string,1:string}', 'num1'=>'string', 'num2'=>'string', 'scale='=>'?int'],
      'bcfloor' => ['string', 'num'=>'string'],
      'bcround' => ['string', 'num'=>'string', 'precision='=>'int', 'mode='=>'\\RoundingMode'],
      'DateTime::createFromTimestamp' => ['static', 'timestamp'=>'int|float'],
      'DateTimeImmutable::createFromTimestamp' => ['static', 'timestamp'=>'int|float'],
      'DOMXPath::registerPHPFunctionNS' => ['void', 'namespaceURI'=>'string', 'name'=>'string', 'callable'=>'callable'],
      'fpow' => ['float', 'num'=>'float', 'exponent'=>'float'],
      'grapheme_str_split' => ['array|false', 'string'=>'string', 'length='=>'int'],
      'http_clear_last_response_headers' => ['void'],
      'http_get_last_response_headers' => ['?array'],
      'intltz_get_iana_id' => ['string|false', 'timezoneId'=>'string'],
      'mb_lcfirst' => ['string', 'string'=>'string', 'encoding='=>'?string'],
      'mb_ltrim' => ['string', 'string'=>'string', 'characters='=>'?string', 'encoding='=>'?string'],
      'mb_rtrim' => ['string', 'string'=>'string', 'characters='=>'?string', 'encoding='=>'?string'],
      'mb_trim' => ['string', 'string'=>'string', 'characters='=>'?string', 'encoding='=>'?string'],
      'mb_ucfirst' => ['string', 'string'=>'string', 'encoding='=>'?string'],
      'opcache_jit_blacklist' => ['void', 'closure'=>'Closure'],
      'pcntl_getcpu' => ['int'],
      'pcntl_getcpuaffinity' => ['array|false', 'process_id='=>'?int'],
      'pcntl_getqos_class' => ['Pcntl\QosClass'],
      'pcntl_setns' => ['bool', 'process_id='=>'?int', 'nstype='=>'int'],
      'pcntl_setqos_class' => ['void', 'qos_class='=>'Pcntl\QosClass'],
      'pcntl_waitid' => ['bool', 'idtype='=>'int', 'id='=>'?int', '&rw_info='=>'array', 'flags='=>'int'],
      'pg_change_password' => ['bool', 'connection'=>'\PgSql\Connection', 'user'=>'string', 'password'=>'string'],
      'pg_jit' => ['array', 'connection='=>'?\PgSql\Connection'],
      'pg_put_copy_data' => ['int', 'connection'=>'\PgSql\Connection', 'cmd'=>'string'],
      'pg_put_copy_end' => ['int', 'connection'=>'\PgSql\Connection', 'error='=>'?string'],
      'pg_result_memory_size' => ['int', 'result'=>'\PgSql\Result'],
      'pg_set_chunked_rows_size' => ['bool', 'connection'=>'\PgSql\Connection', 'size'=>'int'],
      'pg_socket_poll' => ['int', 'socket'=>'mixed', 'read'=>'int', 'write'=>'int', 'timeout='=>'int'],
      'ReflectionClass::getLazyInitializer' => ['?callable', 'object'=>'object'],
      'ReflectionClass::initializeLazyObject' => ['object', 'object'=>'object'],
      'ReflectionClass::isUninitializedLazyObject' => ['bool', 'object'=>'object'],
      'ReflectionClass::markLazyObjectAsInitialized' => ['object', 'object'=>'object'],
      'ReflectionClass::newLazyGhost' => ['object', 'initializer'=>'callable', 'options='=>'int'],
      'ReflectionClass::newLazyProxy' => ['object', 'factory'=>'callable', 'options='=>'int'],
      'ReflectionClass::resetAsLazyGhost' => ['void', 'object'=>'object', 'initializer'=>'callable', 'options='=>'int'],
      'ReflectionClass::resetAsLazyProxy' => ['void', 'object'=>'object', 'factory'=>'callable', 'options='=>'int'],
      'ReflectionClassConstant::isDeprecated' => ['bool'],
      'ReflectionConstant::isDeprecated' => ['bool'],
      'ReflectionGenerator::isClosed' => ['bool'],
      'ReflectionProperty::isDynamic' => ['bool'],
      'ReflectionProperty::isLazy' => ['bool', 'object'=>'object'],
      'ReflectionProperty::setRawValueWithoutLazyInitialization' => ['void', 'object'=>'object', 'value'=>'mixed'],
      'ReflectionProperty::skipLazyInitialization' => ['void', 'object'=>'object'],
      'request_parse_body' => ['array', 'options='=>'?array'],
      'SoapServer::__getLastResponse' => ['?string'],
      'SoapServer::__getLastResponseHeaders' => ['?string'],
      'sodium_crypto_aead_aegis128l_decrypt' => ['string|false', 'ciphertext'=>'string', 'additional_data'=>'string', 'nonce'=>'string', 'key'=>'string'],
      'sodium_crypto_aead_aegis128l_encrypt' => ['string', 'message'=>'string', 'additional_data'=>'string', 'nonce'=>'string', 'key'=>'string'],
      'sodium_crypto_aead_aegis128l_keygen' => ['string'],
  ],
  'changed' => [
      'bind_textdomain_codeset' => [
          'old' => ['string', 'domain'=>'string', 'codeset'=>'?string'],
          'new' => ['string', 'domain'=>'string', 'codeset='=>'?string'],
      ],
      'bindtextdomain' => [
          'old' => ['string', 'domain'=>'string', 'directory'=>'?string'],
          'new' => ['string', 'domain'=>'string', 'directory='=>'?string'],
      ],
      'DateInterval::createFromDateString' => [
          'old' => ['DateInterval|false', 'datetime'=>'string'],
          'new' => ['DateInterval', 'datetime'=>'string'],
      ],
      'exit' => [
          'old' => ['', 'status='=>'string|int'],
          'new' => ['never', 'status='=>'string|int'],
      ],
      'odbc_connect' => [
          'old' => ['resource|false', 'dsn'=>'string', 'user'=>'string', 'password'=>'string', 'cursor_option='=>'int'],
          'new' => ['resource|false', 'dsn'=>'string', 'user'=>'?string', 'password'=>'?string', 'cursor_option='=>'int'],
      ],
      'odbc_error' => [
          'old' => ['string', 'odbc='=>'resource'],
          'new' => ['string', 'odbc='=>'?resource'],
      ],
      'odbc_errormsg' => [
          'old' => ['string', 'odbc='=>'resource'],
          'new' => ['string', 'odbc='=>'?resource'],
      ],
      'odbc_fetch_array' => [
          'old' => ['array|false', 'statement'=>'resource', 'row='=>'int'],
          'new' => ['array|false', 'statement'=>'resource', 'row='=>'?int'],
      ],
      'odbc_fetch_into' => [
          'old' => ['int', 'statement'=>'resource', '&w_array'=>'array', 'row='=>'int'],
          'new' => ['int', 'statement'=>'resource', '&w_array'=>'array', 'row='=>'?int'],
      ],
      'odbc_fetch_object' => [
          'old' => ['stdClass|false', 'statement'=>'resource', 'row='=>'int'],
          'new' => ['stdClass|false', 'statement'=>'resource', 'row='=>'?int'],
      ],
      'odbc_pconnect' => [
          'old' => ['resource|false', 'dsn'=>'string', 'user'=>'string', 'password'=>'string', 'cursor_option='=>'int'],
          'new' => ['resource|false', 'dsn'=>'string', 'user'=>'?string', 'password'=>'?string', 'cursor_option='=>'int'],
      ],
      'openssl_csr_sign' => [
          'old' => ['OpenSSLCertificate|false', 'csr'=>'string|OpenSSLCertificateSigningRequest', 'ca_certificate'=>'string|OpenSSLCertificate|null', 'private_key'=>'string|OpenSSLAsymmetricKey|OpenSSLCertificate|array', 'days'=>'int', 'options='=>'?array', 'serial='=>'int'],
          'new' => ['OpenSSLCertificate|false', 'csr'=>'string|OpenSSLCertificateSigningRequest', 'ca_certificate'=>'string|OpenSSLCertificate|null', 'private_key'=>'string|OpenSSLAsymmetricKey|OpenSSLCertificate|array', 'days'=>'int', 'options='=>'?array', 'serial='=>'int', 'serial_hex='=>'?string'],
      ],
      'pg_select' => [
          'old' => ['string|bool', 'connection'=>'pgsql\connection', 'table_name'=>'string', 'conditions'=>'array', 'flags='=>'int', 'mode='=>'int'],
          'new' => ['string|bool', 'connection'=>'pgsql\connection', 'table_name'=>'string', 'conditions='=>'array', 'flags='=>'int', 'mode='=>'int'],
      ],
      'round' => [
          'old' => ['float', 'num'=>'float', 'precision='=>'int', 'mode='=>'int'],
          'new' => ['float', 'num'=>'float', 'precision='=>'int', 'mode='=>'int|\RoundingMode'],
      ],
      'textdomain' => [
          'old' => ['string', 'domain'=>'?string'],
          'new' => ['string', 'domain='=>'?string'],
      ],
      'xml_set_character_data_handler' => [
          'old' => ['bool', 'parser'=>'XMLParser', 'handler'=>'callable'],
          'new' => ['bool', 'parser'=>'XMLParser', 'handler'=>'?callable'],
      ],
      'xml_set_default_handler' => [
          'old' => ['bool', 'parser'=>'XMLParser', 'handler'=>'callable'],
          'new' => ['bool', 'parser'=>'XMLParser', 'handler'=>'?callable'],
      ],
      'xml_set_element_handler' => [
          'old' => ['bool', 'parser'=>'XMLParser', 'start_handler'=>'callable', 'end_handler'=>'callable'],
          'new' => ['bool', 'parser'=>'XMLParser', 'start_handler'=>'?callable', 'end_handler'=>'?callable'],
      ],
      'xml_set_end_namespace_decl_handler' => [
          'old' => ['bool', 'parser'=>'XMLParser', 'handler'=>'callable'],
          'new' => ['bool', 'parser'=>'XMLParser', 'handler'=>'?callable'],
      ],
      'xml_set_external_entity_ref_handler' => [
          'old' => ['bool', 'parser'=>'XMLParser', 'handler'=>'callable'],
          'new' => ['bool', 'parser'=>'XMLParser', 'handler'=>'?callable'],
      ],
      'xml_set_notation_decl_handler' => [
          'old' => ['bool', 'parser'=>'XMLParser', 'handler'=>'callable'],
          'new' => ['bool', 'parser'=>'XMLParser', 'handler'=>'?callable'],
      ],
      'xml_set_processing_instruction_handler' => [
          'old' => ['bool', 'parser'=>'XMLParser', 'handler'=>'callable'],
          'new' => ['bool', 'parser'=>'XMLParser', 'handler'=>'?callable'],
      ],
      'xml_set_start_namespace_decl_handler' => [
          'old' => ['bool', 'parser'=>'XMLParser', 'handler'=>'callable'],
          'new' => ['bool', 'parser'=>'XMLParser', 'handler'=>'?callable'],
      ],
      'xml_set_unparsed_entity_decl_handler' => [
          'old' => ['bool', 'parser'=>'XMLParser', 'handler'=>'callable'],
          'new' => ['bool', 'parser'=>'XMLParser', 'handler'=>'?callable'],
      ],
  ],
  'removed' => [
  ],
];
