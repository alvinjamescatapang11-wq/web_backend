<?php
defined('PREVENT_DIRECT_ACCESS') OR exit('No direct script access allowed');

require_once APP_DIR . 'libraries/Auth_context.php';
require_once APP_DIR . 'libraries/Api_response.php';

/**
 * POST /api/imports/master-list  { csv, filename, commit }
 * commit = false returns a preview (what would be created, updated or left
 * alone, and every row error) without writing anything.
 */
class Master_list extends Controller
{
    const MAX_ROWS = 1000;

    // Accepted spellings for each column (compared without spaces, dots,
    // underscores or case), so office spreadsheets import without renaming.
    private $aliases = [
        'rsbsaNumber' => ['rsbsanumber', 'rsbsano', 'rsbsa', 'rsbsaid', 'registrynumber', 'registryno', 'referencenumber'],
        'barangay' => ['barangay', 'brgy', 'barangayname'],
        'firstName' => ['firstname', 'givenname'],
        'middleName' => ['middlename'],
        'lastName' => ['lastname', 'surname', 'familyname'],
        'suffix' => ['suffix', 'extname', 'extensionname', 'nameextension'],
        'sex' => ['sex', 'gender'],
        'birthDate' => ['birthdate', 'dateofbirth', 'birthday'],
        'phone' => ['phone', 'mobile', 'mobilenumber', 'contactnumber', 'contactno'],
        'address' => ['address', 'homeaddress'],
        'primaryLivelihood' => ['primarylivelihood', 'livelihood', 'mainlivelihood'],
        'farmName' => ['farmname', 'parcelname', 'parcel', 'farm'],
        'locationDescription' => ['locationdescription', 'location', 'farmlocation', 'parcellocation'],
        'ownershipType' => ['ownershiptype', 'ownership', 'tenure', 'tenurialstatus'],
        'latitude' => ['latitude', 'lat'],
        'longitude' => ['longitude', 'lng', 'lon', 'long'],
        'areaHectares' => ['areahectares', 'area', 'areaha', 'parcelarea', 'farmarea', 'farmsize'],
        'commodity' => ['commodity', 'crop', 'cropvariety', 'variety'],
        'plantingDate' => ['plantingdate', 'dateplanted', 'planted'],
        'expectedHarvestDate' => ['expectedharvestdate', 'expectedharvest', 'harvestdate'],
        'season' => ['season', 'croppingseason'],
    ];
    private $required = ['rsbsaNumber', 'barangay', 'firstName', 'lastName', 'farmName'];

    public function import()
    {
        $length = isset($_SERVER['CONTENT_LENGTH']) ? (int) $_SERVER['CONTENT_LENGTH'] : 0;
        if ($length > 4200000) {
            (new Api_response())->error('request_too_large', 'The master list must be smaller than 4 MB.', 413);
        }
        $body = $this->request->json();
        if (!is_array($body) || !isset($body['csv']) || !is_string($body['csv']) || trim($body['csv']) === '') {
            (new Api_response())->error('invalid_request', 'Provide the master list as CSV text.', 400);
        }
        $commit = !empty($body['commit']);
        $filename = isset($body['filename']) && is_string($body['filename'])
            ? substr(basename(str_replace('\\', '/', trim($body['filename']))) ?: 'master-list.csv', 0, 255)
            : 'master-list.csv';

        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $body['csv']);
        rewind($stream);
        $headerRow = fgetcsv($stream, 0, ',', '"', '\\');
        if (!$headerRow) {
            fclose($stream);
            (new Api_response())->error('invalid_csv', 'The file must start with a header row.', 422);
        }
        $headerRow[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $headerRow[0]);
        $columns = [];
        $unknown = [];
        foreach ($headerRow as $index => $header) {
            $key = strtolower(preg_replace('/[^a-z0-9]/i', '', (string) $header));
            $field = null;
            foreach ($this->aliases as $name => $spellings) {
                if (in_array($key, $spellings, true)) { $field = $name; break; }
            }
            if ($field === null) {
                if ($key !== '') $unknown[] = trim((string) $header);
                continue;
            }
            if (isset($columns[$field])) {
                fclose($stream);
                (new Api_response())->error('invalid_csv_headers', "Two columns map to {$field}. Keep only one.", 422);
            }
            $columns[$field] = $index;
        }
        $missing = array_values(array_diff($this->required, array_keys($columns)));
        if ($missing) {
            fclose($stream);
            (new Api_response())->error('invalid_csv_headers', 'Missing required columns: ' . implode(', ', $missing) . '.', 422);
        }

        $rows = [];
        $line = 1;
        while (($values = fgetcsv($stream, 0, ',', '"', '\\')) !== false) {
            $line++;
            if ($values === [null] || trim(implode('', array_map('strval', $values))) === '') continue;
            if (count($rows) >= self::MAX_ROWS) {
                fclose($stream);
                (new Api_response())->error('too_many_rows', 'A master list import is limited to ' . self::MAX_ROWS . ' rows. Split the file by barangay.', 422);
            }
            $mapped = [];
            foreach ($columns as $field => $index) {
                $mapped[$field] = trim((string) ($values[$index] ?? ''));
            }
            $rows[] = ['line' => $line, 'values' => $mapped];
        }
        fclose($stream);
        if (!$rows) {
            (new Api_response())->error('empty_csv', 'The file has a header row but no data rows.', 422);
        }

        $user = Auth_context::user();
        $this->call->model('Master_list_model');
        $result = $this->Master_list_model->process($user, $rows, $commit);
        $result['committed'] = $commit;
        $result['ignoredColumns'] = $unknown;
        if ($commit) {
            $this->call->model('Data_transfer_model');
            $errors = array_values(array_map(static function ($row) {
                return ['line' => $row['line'], 'message' => $row['error']];
            }, array_filter($result['rows'], static function ($row) { return isset($row['error']); })));
            $result['importId'] = $this->Data_transfer_model->record_import(
                $user, $filename, count($rows), count($rows) - count($errors), $errors, 'master_list'
            );
        }
        (new Api_response())->success($result);
    }
}
