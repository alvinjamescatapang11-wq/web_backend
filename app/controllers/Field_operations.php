<?php
defined('PREVENT_DIRECT_ACCESS') OR exit('No direct script access allowed');

require_once APP_DIR . 'libraries/Auth_context.php';
require_once APP_DIR . 'libraries/Api_response.php';

/**
 * Endpoints behind the farm map: a farm's summary for the side panel,
 * parcel outlines, and recording one planting for several farms at once.
 */
class Field_operations extends Controller
{
    const MAX_BATCH_FARMS = 200;

    public function farm_summary($id)
    {
        $farmId = $this->positive_integer($id);
        if (!$farmId) {
            (new Api_response())->error('invalid_id', 'The farm ID is invalid.', 422);
        }
        $this->call->model('Field_operations_model');
        $summary = $this->Field_operations_model->farm_summary(Auth_context::user(), $farmId);
        if (!$summary) {
            (new Api_response())->error('not_found', 'The farm was not found in your authorized scope.', 404);
        }
        (new Api_response())->success($summary);
    }

    public function update_boundary($id)
    {
        $farmId = $this->positive_integer($id);
        if (!$farmId) {
            (new Api_response())->error('invalid_id', 'The farm ID is invalid.', 422);
        }
        $body = $this->request->json();
        if (!is_array($body) || !array_key_exists('outline', $body)) {
            (new Api_response())->error('invalid_request', 'Provide the parcel outline as a list of [latitude, longitude] points, or null to clear it.', 400);
        }
        $ring = $body['outline'];
        if ($ring !== null) {
            if (!is_array($ring) || count($ring) < 3 || count($ring) > 300) {
                (new Api_response())->error('invalid_outline', 'An outline needs between 3 and 300 points.', 422);
            }
            foreach ($ring as $point) {
                if (!is_array($point) || count($point) !== 2 || !is_numeric($point[0]) || !is_numeric($point[1])
                    || (float) $point[0] < -90 || (float) $point[0] > 90 || (float) $point[1] < -180 || (float) $point[1] > 180) {
                    (new Api_response())->error('invalid_outline', 'Each outline point must be a valid [latitude, longitude] pair.', 422);
                }
            }
            $ring = array_values(array_map(static function ($point) {
                return [(float) $point[0], (float) $point[1]];
            }, $ring));
        }

        $this->call->model('Field_operations_model');
        try {
            $result = $this->Field_operations_model->update_boundary(Auth_context::user(), $farmId, $ring);
        } catch (InvalidArgumentException $exception) {
            (new Api_response())->error('invalid_outline', $exception->getMessage(), 422);
        }
        if (!$result) {
            (new Api_response())->error('not_found', 'The farm was not found in your authorized scope.', 404);
        }
        (new Api_response())->success($result);
    }

    /**
     * Records the same planting (one variety or crop, one date) on several
     * farms, for blocks that plant together on the irrigation schedule. Each
     * farm uses its own farmer and area; farms outside the user's scope or
     * already holding that planting are skipped and reported.
     */
    public function batch_plantings()
    {
        $body = $this->request->json();
        if (!is_array($body)) {
            (new Api_response())->error('invalid_request', 'Provide the batch planting as a JSON object.', 400);
        }
        $type = $body['type'] ?? '';
        if (!in_array($type, ['rice', 'crop'], true)) {
            (new Api_response())->error('invalid_type', 'Type must be rice or crop.', 422);
        }
        $farmIds = $body['farmIds'] ?? null;
        if (!is_array($farmIds) || !$farmIds || count($farmIds) > self::MAX_BATCH_FARMS) {
            (new Api_response())->error('invalid_farms', 'Choose between 1 and ' . self::MAX_BATCH_FARMS . ' farms.', 422);
        }
        $farmIds = array_values(array_unique(array_filter(array_map([$this, 'positive_integer'], $farmIds))));
        $plantingDate = $this->date_value($body['plantingDate'] ?? null);
        if (!$plantingDate) {
            (new Api_response())->error('invalid_plantingDate', 'Provide a valid planting date (YYYY-MM-DD).', 422);
        }
        $expectedHarvestDate = null;
        if (($body['expectedHarvestDate'] ?? '') !== '') {
            $expectedHarvestDate = $this->date_value($body['expectedHarvestDate']);
            if (!$expectedHarvestDate || $expectedHarvestDate < $plantingDate) {
                (new Api_response())->error('invalid_expectedHarvestDate', 'The expected harvest date must be on or after the planting date.', 422);
            }
        }
        $commodityId = $this->positive_integer($type === 'rice' ? ($body['riceVarietyId'] ?? null) : ($body['cropTypeId'] ?? null));
        if (!$commodityId) {
            (new Api_response())->error('invalid_commodity', $type === 'rice' ? 'Choose a rice variety.' : 'Choose a crop type.', 422);
        }
        $season = $this->short_text($body['season'] ?? null, 80);
        $notes = $this->short_text($body['notes'] ?? null, 5000);

        $user = Auth_context::user();
        $this->call->model('Field_operations_model');
        $farms = $this->Field_operations_model->farms_for_batch($user, $farmIds);
        $found = array_column($farms, null, 'id');
        $created = [];
        $skipped = [];
        foreach ($farmIds as $farmId) {
            if (!isset($found[$farmId])) {
                $skipped[] = ['farmId' => $farmId, 'reason' => 'Not found in your authorized scope.'];
                continue;
            }
            $farm = $found[$farmId];
            if ($this->Field_operations_model->planting_exists($type, $farmId, $plantingDate, $commodityId)) {
                $skipped[] = ['farmId' => $farmId, 'farmName' => $farm['farm_name'], 'reason' => 'Already recorded for this date.'];
                continue;
            }
            try {
                if ($type === 'rice') {
                    $this->call->model('Rice_management_model');
                    $result = $this->Rice_management_model->create_planting($user, [
                        'farmerId' => (int) $farm['farmer_id'], 'farmId' => $farmId, 'riceVarietyId' => $commodityId,
                        'barangayId' => (int) $farm['barangay_id'], 'plantingDate' => $plantingDate,
                        'areaHectares' => $farm['area_hectares'] === null ? null : (float) $farm['area_hectares'],
                        'season' => $season, 'notes' => $notes,
                    ]);
                    $created[] = ['farmId' => $farmId, 'farmName' => $farm['farm_name'], 'id' => is_array($result) ? ($result['id'] ?? null) : $result];
                } else {
                    $this->call->model('Crop_livestock_model');
                    $id = $this->Crop_livestock_model->create_crop_planting($user, [
                        'farmerId' => (int) $farm['farmer_id'], 'farmId' => $farmId, 'cropTypeId' => $commodityId,
                        'plantingDate' => $plantingDate, 'expectedHarvestDate' => $expectedHarvestDate,
                        'areaHectares' => $farm['area_hectares'] === null ? null : (float) $farm['area_hectares'],
                        'season' => $season, 'notes' => $notes,
                    ]);
                    $created[] = ['farmId' => $farmId, 'farmName' => $farm['farm_name'], 'id' => $id];
                }
            } catch (InvalidArgumentException $exception) {
                $skipped[] = ['farmId' => $farmId, 'farmName' => $farm['farm_name'], 'reason' => $exception->getMessage()];
            }
        }
        (new Api_response())->success(['created' => $created, 'skipped' => $skipped], $created ? 201 : 200);
    }

    public function planting_seasons()
    {
        $this->call->model('Field_operations_model');
        (new Api_response())->success($this->Field_operations_model->planting_seasons(Auth_context::user()));
    }

    /** POST { fromSeason, barangayId?, commit } — preview, then copy a season forward. */
    public function copy_season()
    {
        $body = $this->request->json();
        $fromSeason = is_array($body) && isset($body['fromSeason']) && is_string($body['fromSeason']) ? trim($body['fromSeason']) : '';
        if ($fromSeason === '' || strlen($fromSeason) > 80) {
            (new Api_response())->error('invalid_season', 'Choose the season to copy.', 422);
        }
        $user = Auth_context::user();
        $barangayId = $this->positive_integer($body['barangayId'] ?? null);
        if ($user['role_slug'] === 'barangay_personnel') {
            $barangayId = (int) $user['barangay_id'];
        }
        $this->call->model('Field_operations_model');
        try {
            $result = $this->Field_operations_model->copy_season($user, $fromSeason, $barangayId, !empty($body['commit']));
        } catch (InvalidArgumentException $exception) {
            (new Api_response())->error('invalid_season', $exception->getMessage(), 422);
        }
        (new Api_response())->success($result, !empty($body['commit']) ? 201 : 200);
    }

    private function positive_integer($value)
    {
        $id = filter_var($value, FILTER_VALIDATE_INT);
        return $id !== false && $id > 0 ? $id : null;
    }

    private function date_value($value)
    {
        if (!is_string($value)) {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', trim($value));
        return $date && $date->format('Y-m-d') === trim($value) ? $date->format('Y-m-d') : null;
    }

    private function short_text($value, $max)
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        $value = trim($value);
        if (strlen($value) > $max) {
            (new Api_response())->error('invalid_text', 'A text field is too long.', 422);
        }
        return $value;
    }
}
