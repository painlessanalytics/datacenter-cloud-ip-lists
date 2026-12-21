<?php
// update_provider_lists.php
/**
 * Script to update provider lists from their officially posted ip ranges lists.
 */

// Composer autoload
if( file_exists( dirname(__FILE__) . '/vendor/autoload.php' ) ) {
  require_once 'vendor/autoload.php';
}

require_once dirname(__FILE__) . '/cidr.include.php';

// Store in microseconds time script started
$startTime = microtime(true);

// Load sources.json to php array
$sourcesFilePath = dirname(dirname(__FILE__)) . '/data/sources/sources.json';
$sourcesJson = file_get_contents($sourcesFilePath);
$sourcesArray = json_decode($sourcesJson, true);

// Download the first round of files (pre-download list)
$preDownloadLists = cidrDownload($sourcesArray['pre_download_list']);

if( $preDownloadLists instanceof Exception ) {
  echo "Error downloading pre-download list files: " . $preDownloadLists->getMessage() . "\n";
  exit(1);
}

// Check each pre downloaded file to see if we need to do any special processing
foreach( $preDownloadLists as $providerName => $fileContents ) {

  // Handle special case for Azure to get the date for the ip-list URL
  // If the provider name starts with 'azure, then we need to get the date from the .json file download link
  if( strpos($providerName, 'azure') === 0 ) {
    if( preg_match('/\/ServiceTags_(?:[^_]+)_(\d{8})\.json/is', $fileContents, $matches) ) {
      $sourcesArray['download_list'][$providerName] = str_replace('%YYYYMMDD%', $matches[1], $sourcesArray['replace_download_list'][$providerName]);
      echo "Added $providerName download URL: " . $sourcesArray['download_list'][$providerName] . "\n";
    } else {
      echo "$providerName download URL not added: Date not found in pre-download file.\n";
    }
  }
}

// Download the actual provider ip-list files
$downloadLists = cidrDownload($sourcesArray['download_list']);
if( $downloadLists instanceof Exception ) {
  echo "Error downloading download list files: " . $downloadLists->getMessage() . "\n";
  exit(1);
}
echo "Provider source files downloaded in " . round((microtime(true) - $startTime), 2) . " seconds.\n";

// Add the post-download list files to the download lists for processing last
$downloadLists = array_merge($downloadLists, $sourcesArray['post_download_list']);
$azureLists = [];

// Set timestamp for creating lists
$createTime = microtime(true);

foreach( $downloadLists as $providerName => $fileContents ) {

  // For debugging purposes:
  // $filePathOrig = dirname(dirname(__FILE__)) . '/lists/source/' . $providerName . '.orig';
  // file_put_contents($filePathOrig, $fileContents);
  
  $dataToSave = [];
  $dataToSave['combined'] = []; // ipv4 + ipv6
  $dataToSave['ipv4'] = [];
  $dataToSave['ipv6'] = [];

  // Handle special case for provider names with underscores, we combine the records into 1 file assuming  they are 2 (or more) separate lists
  if( preg_match('/^([^_]*)\_(.*)$/is', $providerName, $matches) ) {
    $ipVersion = $matches[2]; // ipv4 or ipv6
    $providerShorterName = $matches[1];

    // Azure special case
    if( $providerShorterName === 'azure' ) {
      // For azure we need to combine the ipv4 and ipv6 lists into 1 file
      $azureLists[$providerName] = $fileContents;
    }

    continue; // Skip saving here, will merge together in post download step
  }

  echo "$providerName: \n";
  switch( $providerName ) {
    case 'aws':
      $dataToSave = parseAWSIPRanges($fileContents);
      break;
    case 'azure':
      $dataToSave = parseAzureIPRanges($azureLists);
      break;
    case 'google-cloud':
      $dataToSave = parseGoogleCloudIPRanges($fileContents);
      break;
    case 'digitalocean':
      $dataToSave = parseDigitalOceanIPRanges($fileContents);
      break;
    case 'cloudflare':
      $dataToSave = parseCloudflareIPRanges($downloadLists[$providerName . '_ipv4'] ?? '', $downloadLists[$providerName . '_ipv6'] ?? '');
      break;
    case 'oracle-cloud':
      $dataToSave = parseOracleCloudIPRanges($fileContents);
      break;
    case 'linode':
      // Linode uses Akamai for their IP ranges
      $dataToSave = parseLinodeIPRanges($fileContents);
      break;
    case 'github':
      $dataToSave = parseGithubIPRanges($fileContents);
      break;
    case 'icloud':
      $dataToSave = parseICloudIPRanges($fileContents);
      break;
    case 'anthropic':
      $dataToSave = parseAnthropicIPRanges($fileContents);
      break;
    default:
      break;
  }

  if( empty($dataToSave['combined']) ) {
    echo "\tNo data to save for $providerName, skipping.\n";
    continue;
  }

  // Destination for provider source files
  $filePath = dirname(dirname(__FILE__)) . '/lists/source/' . $providerName . '.txt';
  $filePathIPv4 = dirname(dirname(__FILE__)) . '/lists/source/' . $providerName . '-ipv4.txt';
  $filePathIPv6 = dirname(dirname(__FILE__)) . '/lists/source/' . $providerName . '-ipv6.txt';

  // Safeguard against shrunken data: a source can return a valid-but-partial
  // response (e.g. a truncated file or a mostly-empty JSON payload) that parses
  // to only a handful of records. Writing it would clobber a good previous
  // version. Require at least 5 records in the new list, unless the previous
  // version had fewer than 10 records (in which case the provider legitimately
  // publishes only a few ranges, or this is a brand-new list, so we allow it).
  $newRecordCount = count($dataToSave['combined']);
  $previousRecordCount = countRecordsInFile($filePath);
  if( $newRecordCount < 5 && $previousRecordCount >= 10 ) {
    echo "\tShrunken data detected for $providerName: $newRecordCount new record(s) vs $previousRecordCount previous record(s). Keeping previous version, skipping.\n";
    continue;
  }

  // Save lists to files
  file_put_contents($filePath, implode("\n", $dataToSave['combined']));
  echo "\tlists/source/" . basename($filePath) . "\n";
  if( !empty($dataToSave['ipv4']) ) {
    file_put_contents($filePathIPv4, implode("\n", $dataToSave['ipv4']));
    echo "\tlists/source/" . basename($filePathIPv4) . "\n";
  } else {
    // Unable to save IPv4 file, skipping.
    echo "\tlists/source/" . basename($filePathIPv4) . " (skipped, no IPv4 data)\n";
  }
  if( !empty($dataToSave['ipv6']) ) {
    file_put_contents($filePathIPv6, implode("\n", $dataToSave['ipv6']));
    echo "\tlists/source/" . basename($filePathIPv6) . "\n";
  } else {
    // Unable to save IPv6 file, skipping.
    echo "\tlists/source/" . basename($filePathIPv6) . " (skipped, no IPv6 data)\n";
  }

  // Make versions of the files that are aggregated (simplified)
  $aggregatedFilePath = dirname(dirname(__FILE__)) . '/lists/source/aggregated/' . $providerName . '.txt';
  $aggregatedFilePathIPv4 = dirname(dirname(__FILE__)) . '/lists/source/aggregated/' . $providerName . '-ipv4.txt';
  $aggregatedFilePathIPv6 = dirname(dirname(__FILE__)) . '/lists/source/aggregated/' . $providerName . '-ipv6.txt';
  $dataToSave['combined'] = []; // free up memory
  $aggregatedDataToSave = [];
  $aggregatedDataToSave['combined'] = [];
  $aggregatedDataToSave['ipv4'] = [];
  $aggregatedDataToSave['ipv6'] = [];
  if( !empty($dataToSave['ipv4']) ) {
    $aggregatedDataToSave['ipv4'] = aggregateIPv4Cidrs($dataToSave['ipv4']);
    $aggregatedDataToSave['combined'] = array_merge($aggregatedDataToSave['combined'], $aggregatedDataToSave['ipv4']);
  }

  if( !empty($dataToSave['ipv6']) ) {
    $aggregatedDataToSave['ipv6'] = aggregateIPv6Cidrs($dataToSave['ipv6']);
    $aggregatedDataToSave['combined'] = array_merge($aggregatedDataToSave['combined'], $aggregatedDataToSave['ipv6']);
  }
  file_put_contents($aggregatedFilePath, implode("\n", $aggregatedDataToSave['combined']));
  echo "\tlists/source/aggregated/" . basename($aggregatedFilePath) . "\n";
  if( !empty($aggregatedDataToSave['ipv4']) ) {
    file_put_contents($aggregatedFilePathIPv4, implode("\n", $aggregatedDataToSave['ipv4']));
    echo "\tlists/source/aggregated/" . basename($aggregatedFilePathIPv4) . "\n";
  } else {
    // Unable to save aggregated IPv4 file, skipping.
    echo "\tlists/source/aggregated/" . basename($aggregatedFilePathIPv4) . " (skipped, no IPv4 data)\n";
  }
  if( !empty($aggregatedDataToSave['ipv6']) ) {
    file_put_contents($aggregatedFilePathIPv6, implode("\n", $aggregatedDataToSave['ipv6']));
    echo "\tlists/source/aggregated/" . basename($aggregatedFilePathIPv6) . "\n";
  } else {
    // Unable to save aggregated IPv6 file, skipping.
    echo "\tlists/source/aggregated/" . basename($aggregatedFilePathIPv6) . " (skipped, no IPv6 data)\n";
  }
}

echo "Provider source files created in " . round((microtime(true) - $createTime), 2) . " seconds.\n";
$memoryUsage = memory_get_peak_usage(true);
echo sprintf("Peak memory usage: %s bytes (%.2f MB)\n", number_format($memoryUsage), $memoryUsage / (1024 * 1024)); 

// Count the number of records (non-empty lines) in an existing list file.
// Returns 0 if the file does not exist or is empty.
function countRecordsInFile($filePath) {
  if( !file_exists($filePath) ) {
    return 0;
  }
  $contents = trim(file_get_contents($filePath));
  if( $contents === '' ) {
    return 0;
  }
  return count(explode("\n", $contents));
}

function parseAWSIPRanges($jsonContents) {
  $dataToSave = [];
  $dataToSave['combined'] = [];
  // We will use the IP address as a key to avoid duplicates, performs faster than checking the array during iteration
  $dataToSave['ipv4'] = [];
  $dataToSave['ipv6'] = [];

  $jsonData = json_decode($jsonContents, true);
  if( isset($jsonData['prefixes']) ) {
    foreach( $jsonData['prefixes'] as $prefixRecord ) {
      if( isset($prefixRecord['ip_prefix']) ) {
        $dataToSave['ipv4'][ $prefixRecord['ip_prefix'] ] = $prefixRecord['ip_prefix'];
      }
    }
  }
  if( isset($jsonData['ipv6_prefixes']) ) {
    foreach( $jsonData['ipv6_prefixes'] as $prefixRecord ) {
      if( isset($prefixRecord['ipv6_prefix']) ) {
        $dataToSave['ipv6'][ $prefixRecord['ipv6_prefix'] ] = $prefixRecord['ipv6_prefix'];
      }
    }
  }
  // Convert the keys to numeric indexes for efficiency
  $dataToSave['ipv4'] = array_values($dataToSave['ipv4']);
  $dataToSave['ipv6'] = array_values($dataToSave['ipv6']);
  return sortAndCombineData($dataToSave);
}

// This function is not working yet, Azure changed their IP list format recently
function parseAzureIPRanges($jsonContentsList) {
  $dataToSave = [];
  $dataToSave['combined'] = [];
  // We will use the IP address as a key to avoid duplicates, performs faster than checking the array during iteration
  $dataToSave['ipv4'] = []; 
  $dataToSave['ipv6'] = [];

  foreach( $jsonContentsList as $key => $jsonContents ) {
    $jsonData = json_decode($jsonContents, true);
    if( isset($jsonData['values']) ) {
      foreach( $jsonData['values'] as $valueRecord ) {
        if( isset($valueRecord['properties']['addressPrefixes']) ) {
          foreach( $valueRecord['properties']['addressPrefixes'] as $prefix ) {

            if( filter_var(explode('/', $prefix)[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ) {
              $dataToSave['ipv4'][$prefix] = $prefix; // We will invert the array when we are done
            } elseif( filter_var(explode('/', $prefix)[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ) {
              $dataToSave['ipv6'][$prefix] = $prefix; // We will invert the array when we are done
            } else {
              echo "Unrecognized prefix format: $prefix\n";
            }
          }
        } else {
          return new Exception("Unexpected Azure IP list format, 'addressPrefixes' key not found in value record.");
        }
      }
    } else {
      return new Exception("Unexpected Azure IP list format, 'values' key not found.");
    }
  }
  
  // Convert the keys to numeric indexes for efficiency
  $dataToSave['ipv4'] = array_values($dataToSave['ipv4']);
  $dataToSave['ipv6'] = array_values($dataToSave['ipv6']);
  return sortAndCombineData($dataToSave);
}

function parseGoogleCloudIPRanges($jsonContents) {
  $dataToSave = [];
  $dataToSave['combined'] = [];
  // We will use the IP address as a key to avoid duplicates, performs faster than checking the array during iteration
  $dataToSave['ipv4'] = [];
  $dataToSave['ipv6'] = [];

  $jsonData = json_decode($jsonContents, true);
  if( isset($jsonData['prefixes']) ) {
    foreach( $jsonData['prefixes'] as $prefixRecord ) {
      if( isset($prefixRecord['ipv4Prefix']) ) {
        $dataToSave['ipv4'][ $prefixRecord['ipv4Prefix'] ] = $prefixRecord['ipv4Prefix'];
      }
      if( isset($prefixRecord['ipv6Prefix']) ) {
        $dataToSave['ipv6'][ $prefixRecord['ipv6Prefix'] ] = $prefixRecord['ipv6Prefix'];
      }
    }
  }
  // Convert the keys to numeric indexes for efficiency
  $dataToSave['ipv4'] = array_values($dataToSave['ipv4']);
  $dataToSave['ipv6'] = array_values($dataToSave['ipv6']);
  return sortAndCombineData($dataToSave);
}

// Parse digital ocean ip ranges from a csv file, we only need the first column from each row
function parseDigitalOceanIPRanges($csvContents) {
  $dataToSave = [];
  $dataToSave['combined'] = [];
  // We will use the IP address as a key to avoid duplicates, performs faster than checking the array during iteration
  $dataToSave['ipv4'] = [];
  $dataToSave['ipv6'] = [];

  $lines = explode("\n", trim($csvContents));
  foreach( $lines as $line ) {
    $columns = str_getcsv($line, ',', '"', '\\');
    if( !empty($columns[0]) ) {
      $prefix = trim($columns[0]);
      if( filter_var($prefix, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) || strpos($prefix, '/') !== false && filter_var(explode('/', $prefix)[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ) {
        $dataToSave['ipv4'][$prefix] = $prefix;
      } elseif( filter_var($prefix, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) || strpos($prefix, '/') !== false && filter_var(explode('/', $prefix)[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ) {
        $dataToSave['ipv6'][$prefix] = $prefix;
      }
    }
  }
  // Convert the keys to numeric indexes for efficiency
  $dataToSave['ipv4'] = array_values($dataToSave['ipv4']);
  $dataToSave['ipv6'] = array_values($dataToSave['ipv6']);
  return sortAndCombineData($dataToSave);
}

function parseCloudflareIPRanges($ipv4Contents = '', $ipv6Contents = '') {
  $dataToSave = [];
  $dataToSave['ipv6'] = explode("\n", trim($ipv6Contents));
  $dataToSave['ipv4'] = explode("\n", trim($ipv4Contents));
  return sortAndCombineData($dataToSave);
}

// Parse Apple iCloud Private Relay IP ranges from a csv file, we only need the first column from each row.
// This function automatically aggregates the IP ranges to reduce the total number of entries to save memory and improve performance.
function parseICloudIPRanges($fileContents) {
  
  $dataToSave = [];
  $dataToSave['combined'] = [];
  // We will use the IP address as a key to avoid duplicates, performs faster than checking the array during iteration
  $dataToSave['ipv4'] = [];
  $dataToSave['ipv6'] = [];

  $lines = explode("\n", trim($fileContents));
  foreach( $lines as $line ) {
    $columns = str_getcsv($line, ',', '"', '\\');
    if( !empty($columns[0]) ) {
      $prefix = trim($columns[0]);
      if( filter_var(explode('/', $prefix)[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ) {
        $dataToSave['ipv4'][$prefix] = $prefix;
      } elseif( filter_var(explode('/', $prefix)[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ) {
        $dataToSave['ipv6'][$prefix] = $prefix;
      }

      // Auto aggregate iCloud Private Relay IP ranges
      if( count($dataToSave['ipv4']) > 5000 ) {
        $dataToSave['ipv4'] = array_values($dataToSave['ipv4']);
        $dataToSave['ipv4'] = aggregateIPv4Cidrs($dataToSave['ipv4']);
        // Invert back to associative array for further processing
        $dataToSave['ipv4'] = array_combine($dataToSave['ipv4'], $dataToSave['ipv4']);
      }
      if( count($dataToSave['ipv6']) > 20000 ) {
        $dataToSave['ipv6'] = array_values($dataToSave['ipv6']);
        $dataToSave['ipv6'] = aggregateIPv6Cidrs($dataToSave['ipv6']);
        // Invert back to associative array for further processing
        $dataToSave['ipv6'] = array_combine($dataToSave['ipv6'], $dataToSave['ipv6']);
      }
    }
  }
  // Convert the keys to numeric indexes for efficiency
  $dataToSave['ipv4'] = array_values($dataToSave['ipv4']);
  $dataToSave['ipv6'] = array_values($dataToSave['ipv6']);
  // Aggregate one more time
  $dataToSave['ipv4'] = aggregateIPv4Cidrs($dataToSave['ipv4']);
  $dataToSave['ipv6'] = aggregateIPv6Cidrs($dataToSave['ipv6']);
  return sortAndCombineData($dataToSave);
}

function parseOracleCloudIPRanges($jsonContents) {
  $dataToSave = [];
  $dataToSave['combined'] = [];
  // We will use the IP address as a key to avoid duplicates, performs faster than checking the array during iteration
  $dataToSave['ipv4'] = [];
  $dataToSave['ipv6'] = [];

  $jsonData = json_decode($jsonContents, true);
  if( isset($jsonData['regions']) ) {
    foreach( $jsonData['regions'] as $regionRecord ) {
      if( isset($regionRecord['cidrs']) ) {
        foreach( $regionRecord['cidrs'] as $cidrRecord ) {
          if( isset($cidrRecord['cidr']) ) {
            $prefix = $cidrRecord['cidr'];
            if( filter_var(explode('/', $prefix)[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ) {
              $dataToSave['ipv4'][$prefix] = $prefix;
            } elseif( filter_var(explode('/', $prefix)[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ) {
              $dataToSave['ipv6'][$prefix] = $prefix;
            }
          }
        }
      }
    }
  }
  // Convert the keys to numeric indexes for efficiency
  $dataToSave['ipv4'] = array_values($dataToSave['ipv4']);
  $dataToSave['ipv6'] = array_values($dataToSave['ipv6']);
  return sortAndCombineData($dataToSave);
}

// Parse linode ip ranges from a csv file, we only need the first column from each row and we can skip rows that start with a # character.
function parseLinodeIPRanges($jsonContents) {
  $dataToSave = [];
  $dataToSave['combined'] = [];
  // We will use the IP address as a key to avoid duplicates, performs faster than checking the array during iteration
  $dataToSave['ipv4'] = [];
  $dataToSave['ipv6'] = [];
  $lines = explode("\n", trim($jsonContents));
  foreach( $lines as $line ) {
    $columns = str_getcsv($line, ',', '"', '\\');
    if( !empty($columns[0]) && substr(trim($columns[0]), 0, 1) !== '#' ) {
      $prefix = trim($columns[0]);
      if( filter_var(explode('/', $prefix)[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ) {
        $dataToSave['ipv4'][$prefix] = $prefix;
      } elseif( filter_var(explode('/', $prefix)[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ) {
        $dataToSave['ipv6'][$prefix] = $prefix;
      }
    }
  }
  // Convert the keys to numeric indexes for efficiency
  $dataToSave['ipv4'] = array_values($dataToSave['ipv4']);
  $dataToSave['ipv6'] = array_values($dataToSave['ipv6']);
  return sortAndCombineData($dataToSave);
}

function parseGithubIPRanges($jsonContents) {
  $dataToSave = [];
  $dataToSave['combined'] = [];
  // We will use the IP address as a key to avoid duplicates, performs faster than checking the array during iteration
  $dataToSave['ipv4'] = [];
  $dataToSave['ipv6'] = [];
  $sections = ['hooks', 'web', 'git', 'pages', 'actions'];
  $jsonData = json_decode($jsonContents, true);

  foreach( $sections as $section ) {
    if( isset($jsonData[$section]) ) {
      foreach( $jsonData[$section] as $prefix ) {
        if( filter_var(explode('/', $prefix)[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ) {
          $dataToSave['ipv4'][$prefix] = $prefix;
        } elseif( filter_var(explode('/', $prefix)[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ) {
          $dataToSave['ipv6'][$prefix] = $prefix;
        }
      }
    }
  }
  // Convert the keys to numeric indexes for efficiency
  $dataToSave['ipv4'] = array_values($dataToSave['ipv4']);
  $dataToSave['ipv6'] = array_values($dataToSave['ipv6']);
  return sortAndCombineData($dataToSave);
}

// Parse Anthropic (Claude) IP ranges from the markdown version of their published IP addresses page.
// Collects the CIDRs found in the code blocks under the "Outbound IP addresses" and "Inbound IP addresses" headings.
// The "Phased-out IP addresses" section (and any other section) is ignored.
function parseAnthropicIPRanges($markdownContents) {
  $dataToSave = [];
  $dataToSave['combined'] = [];
  $dataToSave['ipv4'] = [];
  $dataToSave['ipv6'] = [];

  $include = false;
  $inCodeBlock = false;
  foreach( explode("\n", $markdownContents) as $line ) {
    $line = trim($line);
    if( strpos($line, '```') === 0 ) {
      $inCodeBlock = !$inCodeBlock;
      continue;
    }
    if( $inCodeBlock ) {
      if( !$include || $line === '' ) {
        continue;
      }
      $parts = explode('/', $line);
      if( filter_var($parts[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ) {
        $dataToSave['ipv4'][$line] = $line;
      } elseif( filter_var($parts[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ) {
        $dataToSave['ipv6'][$line] = $line;
      }
    } elseif( preg_match('/^##\s+(Outbound|Inbound)\s+IP addresses/i', $line) ) {
      $include = true;
    } elseif( preg_match('/^##\s+/', $line) ) {
      $include = false;
    }
  }
  $dataToSave['ipv4'] = array_values($dataToSave['ipv4']);
  $dataToSave['ipv6'] = array_values($dataToSave['ipv6']);
  return sortAndCombineData($dataToSave);
}

// eof