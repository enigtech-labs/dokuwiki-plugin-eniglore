<?php

/**
 * Options for the configuration manager
 */

$meta['namespace'] = ['string', '_pattern' => '/^[^\s:][^\s]*$/', '_caution' => 'warning'];
$meta['threshold'] = ['numeric', '_min' => 0, '_max' => 100];
