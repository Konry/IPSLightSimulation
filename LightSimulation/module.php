<?php

declare(strict_types=1);

require_once __DIR__ . '/LightLogic.php';

/**
 * Light simulation: ramps a dimmer variable along a schedule, with manual and boost switches.
 * See docs/design.md for the behaviour.
 */
class LightSimulation extends IPSModule
{
    private const MODE_AUTO = 0;
    private const MODE_MANUAL = 1;
    private const MODE_BOOST = 2;

    private const STATUS_ACTIVE = 102;
    private const STATUS_INACTIVE = 104;
    private const STATUS_SCHEDULE_INVALID = 201;
    private const STATUS_DIM_MISSING = 202;
    private const STATUS_NO_LOCATION = 203;

    private const LOCATION_MODULE_GUID = '{45E97A63-F870-408A-B259-2933F7EABF74}';

    private const SWITCHES = ['LightSlow', 'LightFast', 'Boost'];
    private const DEFAULT_TARGET = 80;

    public function Create()
    {
        parent::Create();

        $this->RegisterPropertyInteger('DimVariable', 0);
        $this->RegisterPropertyInteger('SwitchVariable', 0);
        $this->RegisterPropertyInteger('ColorVariable', 0);
        $this->RegisterPropertyInteger('ColorValue', 16777215);
        $this->RegisterPropertyInteger('WhiteVariable', 0);
        $this->RegisterPropertyInteger('WhiteLevel', 100);
        $this->RegisterPropertyBoolean('ScaleWhite', true);
        $this->RegisterPropertyString('Schedule', '[]');
        $this->RegisterPropertyInteger('SlowMinutes', 30);
        $this->RegisterPropertyInteger('FastMinutes', 10);
        $this->RegisterPropertyInteger('BoostLevel', 100);
        $this->RegisterPropertyInteger('BoostMinutes', 30);
        $this->RegisterPropertyInteger('BoostRampMinutes', 1);
        $this->RegisterPropertyInteger('StepSeconds', 10);

        $this->RegisterAttributeFloat('CurrentLevel', 0.0);
        $this->RegisterAttributeFloat('RampTarget', 0.0);
        $this->RegisterAttributeBoolean('TargetInitialized', false);
        $this->RegisterAttributeFloat('Speed', 0.0);
        $this->RegisterAttributeInteger('ModeUntil', 0);
        $this->RegisterAttributeInteger('LastTick', 0);
        $this->RegisterAttributeBoolean('CatchUp', false);
        $this->RegisterAttributeBoolean('IsOn', false);
        $this->RegisterAttributeFloat('LastDim', -1.0);
        $this->RegisterAttributeFloat('LastWhite', -1.0);
        $this->RegisterAttributeString('SunDate', '');
        $this->RegisterAttributeInteger('SunriseSeconds', 0);
        $this->RegisterAttributeInteger('SunsetSeconds', 0);

        if (!IPS_VariableProfileExists('LSIM.Mode')) {
            IPS_CreateVariableProfile('LSIM.Mode', 1);
            IPS_SetVariableProfileAssociation('LSIM.Mode', self::MODE_AUTO, 'Auto', '', -1);
            IPS_SetVariableProfileAssociation('LSIM.Mode', self::MODE_MANUAL, 'Manual', '', -1);
            IPS_SetVariableProfileAssociation('LSIM.Mode', self::MODE_BOOST, 'Boost', '', -1);
        }

        $this->RegisterVariableBoolean('LightSlow', 'Light slow', '~Switch', 10);
        $this->RegisterVariableBoolean('LightFast', 'Light fast', '~Switch', 20);
        $this->RegisterVariableBoolean('Boost', 'Boost', '~Switch', 30);
        $this->RegisterVariableInteger('Target', 'Target level', '~Intensity.100', 35);
        $this->RegisterVariableInteger('Level', 'Level', '~Intensity.100', 40);
        $this->RegisterVariableInteger('Mode', 'Mode', 'LSIM.Mode', 50);

        $this->RegisterTimer('Tick', 0, 'LSIM_Tick($_IPS[\'TARGET\']);');
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();

        foreach (array_merge(self::SWITCHES, ['Target']) as $ident) {
            $this->EnableAction($ident);
        }
        if (!$this->ReadAttributeBoolean('TargetInitialized')) {
            $this->SetValue('Target', self::DEFAULT_TARGET);
            $this->WriteAttributeBoolean('TargetInitialized', true);
        }
        $this->SetTimerInterval('Tick', 0);

        $dimId = $this->ReadPropertyInteger('DimVariable');
        if ($dimId === 0) {
            $this->SetStatus(self::STATUS_INACTIVE);
            return;
        }
        if (!IPS_VariableExists($dimId)) {
            $this->SetStatus(self::STATUS_DIM_MISSING);
            $this->LogMessage('Dim variable does not exist', KL_WARNING);
            return;
        }

        $parsed = $this->parseSchedule();
        $this->WriteAttributeString('SunDate', '');
        if ($parsed['error'] !== null) {
            $this->SetStatus(self::STATUS_SCHEDULE_INVALID);
            $this->LogMessage($parsed['error'], KL_WARNING);
        } elseif ($this->hasSunEntries($parsed['entries']) && $this->sunVariableIds() === null) {
            $this->SetStatus(self::STATUS_NO_LOCATION);
            $this->LogMessage('Location control with sunrise and sunset not found, sun based rows are ignored', KL_WARNING);
        } else {
            $this->SetStatus(self::STATUS_ACTIVE);
        }

        // Continue from what the device shows now, so that nothing jumps after a restart or a change.
        $now = $this->Now();
        $level = $this->readDeviceLevel();
        $this->WriteAttributeFloat('CurrentLevel', $level);
        $this->WriteAttributeBoolean('IsOn', $level > 0.0);
        $this->WriteAttributeFloat('LastDim', (float) GetValue($dimId));
        $this->WriteAttributeFloat('LastWhite', -1.0);
        $this->WriteAttributeInteger('LastTick', $now);
        if ($this->GetValue('Mode') === self::MODE_AUTO) {
            $this->beginCatchUp($level, $now);
        }

        $this->SetTimerInterval('Tick', max(1, $this->ReadPropertyInteger('StepSeconds')) * 1000);
    }

    public function RequestAction($Ident, $Value)
    {
        if ($Ident === 'Target') {
            $this->setTargetLevel((int) round((float) $Value));
            return;
        }
        if (!$this->isActive()) {
            return;
        }
        switch ($Ident) {
            case 'LightSlow':
                $this->setLight($Ident, (bool) $Value, $this->slowMinutes());
                break;
            case 'LightFast':
                $this->setLight($Ident, (bool) $Value, $this->fastMinutes());
                break;
            case 'Boost':
                $this->setBoost((bool) $Value);
                break;
            default:
                throw new Exception('Invalid ident: ' . $Ident);
        }
    }

    /** Called by the timer: moves the level one step. */
    public function Tick()
    {
        if (!$this->isActive()) {
            return;
        }
        if (!IPS_VariableExists($this->ReadPropertyInteger('DimVariable'))) {
            $this->SetStatus(self::STATUS_DIM_MISSING);
            $this->LogMessage('Dim variable does not exist', KL_WARNING);
            return;
        }

        $now = $this->Now();
        $last = $this->ReadAttributeInteger('LastTick');
        $seconds = $last > 0 ? max(0, $now - $last) : 0;
        $this->WriteAttributeInteger('LastTick', $now);

        $level = $this->ReadAttributeFloat('CurrentLevel');
        $mode = $this->GetValue('Mode');
        $until = $this->ReadAttributeInteger('ModeUntil');
        if ($mode !== self::MODE_AUTO && $until > 0 && $now >= $until) {
            $this->enterAuto($level, $now);
            $mode = self::MODE_AUTO;
        }

        if ($mode === self::MODE_AUTO) {
            $target = $this->scheduledLevel($now);
            if ($this->ReadAttributeBoolean('CatchUp')) {
                $level = LightLogic::follow($level, $target, $this->ReadAttributeFloat('Speed'), (float) $seconds);
                if ($level === $target) {
                    $this->WriteAttributeBoolean('CatchUp', false);
                }
            } else {
                $level = $target;
            }
        } else {
            $level = LightLogic::follow(
                $level,
                $this->ReadAttributeFloat('RampTarget'),
                $this->ReadAttributeFloat('Speed'),
                (float) $seconds
            );
        }

        $this->WriteAttributeFloat('CurrentLevel', $level);
        $this->SetValue('Level', (int) round($level));
        $this->applyLevel($level);
    }

    protected function Now(): int
    {
        return time();
    }

    // --- commands -------------------------------------------------------------

    private function setLight(string $ident, bool $on, int $minutes): void
    {
        $now = $this->Now();
        $untilNext = LightLogic::secondsUntilNextEntry($this->scheduleEntries($now), $this->secondsOfDay($now));
        $this->startMode(
            self::MODE_MANUAL,
            $on ? (float) $this->GetValue('Target') : 0.0,
            $minutes,
            $untilNext === null ? 0 : $now + $untilNext,
            $now
        );
        $this->setSwitches($on ? $ident : '');
    }

    /**
     * Sets the level that Light slow / Light fast ramp to. If one of them is on, the light ramps to the
     * new level with that ramp (the manual period is not extended); otherwise the value is only stored.
     */
    private function setTargetLevel(int $level): void
    {
        $level = max(0, min(100, $level));
        $this->SetValue('Target', $level);
        if (!$this->isActive() || $this->GetValue('Mode') !== self::MODE_MANUAL) {
            return;
        }
        $minutes = $this->GetValue('LightSlow') ? $this->slowMinutes() : ($this->GetValue('LightFast') ? $this->fastMinutes() : 0);
        if ($minutes > 0) {
            $this->startMode(self::MODE_MANUAL, (float) $level, $minutes, $this->ReadAttributeInteger('ModeUntil'), $this->Now());
        }
    }

    private function setBoost(bool $on): void
    {
        $now = $this->Now();
        if ($on) {
            $this->startMode(
                self::MODE_BOOST,
                (float) $this->ReadPropertyInteger('BoostLevel'),
                max(1, $this->ReadPropertyInteger('BoostRampMinutes')),
                $now + max(1, $this->ReadPropertyInteger('BoostMinutes')) * 60,
                $now
            );
            $this->setSwitches('Boost');
        } elseif ($this->GetValue('Mode') === self::MODE_BOOST) {
            $this->enterAuto($this->ReadAttributeFloat('CurrentLevel'), $now);
        } else {
            $this->SetValue('Boost', false);
        }
    }

    private function startMode(int $mode, float $target, int $minutes, int $until, int $now): void
    {
        $level = $this->ReadAttributeFloat('CurrentLevel');
        $this->WriteAttributeFloat('RampTarget', $target);
        $this->WriteAttributeFloat('Speed', LightLogic::rampSpeed($level, $target, (float) $minutes));
        $this->WriteAttributeInteger('ModeUntil', $until);
        $this->WriteAttributeInteger('LastTick', $now);
        $this->WriteAttributeBoolean('CatchUp', false);
        $this->SetValue('Mode', $mode);
    }

    private function enterAuto(float $level, int $now): void
    {
        $this->SetValue('Mode', self::MODE_AUTO);
        $this->WriteAttributeInteger('ModeUntil', 0);
        $this->setSwitches('');
        $this->beginCatchUp($level, $now);
    }

    /** Auto mode ramps from the actual level to the schedule instead of jumping. */
    private function beginCatchUp(float $level, int $now): void
    {
        $target = $this->scheduledLevel($now);
        $this->WriteAttributeFloat('Speed', LightLogic::rampSpeed($level, $target, (float) $this->fastMinutes()));
        $this->WriteAttributeBoolean('CatchUp', true);
        $this->WriteAttributeInteger('LastTick', $now);
    }

    private function setSwitches(string $active): void
    {
        foreach (self::SWITCHES as $ident) {
            $this->SetValue($ident, $ident === $active);
        }
    }

    // --- device ---------------------------------------------------------------

    private function applyLevel(float $level): void
    {
        $wasOn = $this->ReadAttributeBoolean('IsOn');
        if (!$wasOn && $level <= 0.0) {
            return;
        }

        $dimId = $this->ReadPropertyInteger('DimVariable');
        [$min, $max, $integer] = $this->deviceRange($dimId);
        $dim = LightLogic::percentToDevice($level, $min, $max, $integer);
        if ((float) $dim !== $this->ReadAttributeFloat('LastDim')) {
            RequestAction($dimId, $dim);
            $this->WriteAttributeFloat('LastDim', (float) $dim);
        }

        $switchId = $this->ReadPropertyInteger('SwitchVariable');
        $colorId = $this->ReadPropertyInteger('ColorVariable');
        if ($level > 0.0 && !$wasOn) {
            if ($switchId > 0) {
                RequestAction($switchId, true);
            }
            if ($colorId > 0) {
                RequestAction($colorId, $this->ReadPropertyInteger('ColorValue'));
            }
            $this->WriteAttributeBoolean('IsOn', true);
        }

        $this->applyWhite($level);

        if ($level <= 0.0) {
            if ($switchId > 0) {
                RequestAction($switchId, false);
            }
            $this->WriteAttributeBoolean('IsOn', false);
        }
    }

    private function applyWhite(float $level): void
    {
        $whiteId = $this->ReadPropertyInteger('WhiteVariable');
        if ($whiteId === 0) {
            return;
        }
        $percent = 0.0;
        if ($level > 0.0) {
            $percent = (float) $this->ReadPropertyInteger('WhiteLevel');
            if ($this->ReadPropertyBoolean('ScaleWhite')) {
                $percent *= $level / 100.0;
            }
        }
        [$min, $max, $integer] = $this->deviceRange($whiteId);
        $value = LightLogic::percentToDevice($percent, $min, $max, $integer);
        if ((float) $value !== $this->ReadAttributeFloat('LastWhite')) {
            RequestAction($whiteId, $value);
            $this->WriteAttributeFloat('LastWhite', (float) $value);
        }
    }

    /** Level in percent as the device shows it now (0 if the switch variable is off). */
    private function readDeviceLevel(): float
    {
        $switchId = $this->ReadPropertyInteger('SwitchVariable');
        if ($switchId > 0 && IPS_VariableExists($switchId) && !GetValue($switchId)) {
            return 0.0;
        }
        $dimId = $this->ReadPropertyInteger('DimVariable');
        [$min, $max] = $this->deviceRange($dimId);
        return LightLogic::deviceToPercent((float) GetValue($dimId), $min, $max);
    }

    /** @return array{0: float, 1: float, 2: bool} min, max, is integer; 0..100 without a usable profile */
    private function deviceRange(int $variableId): array
    {
        $info = IPS_GetVariable($variableId);
        $min = 0.0;
        $max = 100.0;
        $profile = $info['VariableCustomProfile'] !== '' ? $info['VariableCustomProfile'] : $info['VariableProfile'];
        if ($profile !== '' && IPS_VariableProfileExists($profile)) {
            $data = IPS_GetVariableProfile($profile);
            if ($data['MaxValue'] > $data['MinValue']) {
                $min = (float) $data['MinValue'];
                $max = (float) $data['MaxValue'];
            }
        }
        return [$min, $max, $info['VariableType'] === 1];
    }

    // --- helpers --------------------------------------------------------------

    private function isActive(): bool
    {
        return in_array(
            $this->GetStatus(),
            [self::STATUS_ACTIVE, self::STATUS_SCHEDULE_INVALID, self::STATUS_NO_LOCATION],
            true
        );
    }

    /** @return array{entries: array, error: ?string} entries are empty if the schedule is invalid */
    private function parseSchedule(): array
    {
        $parsed = LightLogic::parseSchedule(
            $this->ReadPropertyString('Schedule'),
            $this->slowMinutes(),
            $this->fastMinutes()
        );
        if ($parsed['error'] !== null) {
            $parsed['entries'] = [];
        }
        return $parsed;
    }

    private function scheduledLevel(int $now): float
    {
        return LightLogic::scheduledLevel($this->scheduleEntries($now), $this->secondsOfDay($now));
    }

    /** Schedule entries as times of day for today (sun based rows resolved). */
    private function scheduleEntries(int $now): array
    {
        $entries = $this->parseSchedule()['entries'];
        [$sunrise, $sunset] = $this->hasSunEntries($entries) ? $this->sunTimes($now) : [null, null];
        return LightLogic::resolveSchedule($entries, $sunrise, $sunset);
    }

    private function hasSunEntries(array $entries): bool
    {
        foreach ($entries as $entry) {
            if ($entry['base'] !== 'fixed') {
                return true;
            }
        }
        return false;
    }

    /**
     * Today's sunrise and sunset as seconds since midnight, null if unknown.
     * The Location control variables show the NEXT occurrence and jump to tomorrow when the event
     * happens, so the values are read once per day (first read after midnight) and kept.
     *
     * @return array{0: ?int, 1: ?int}
     */
    private function sunTimes(int $now): array
    {
        $today = date('Y-m-d', $now);
        if ($this->ReadAttributeString('SunDate') === $today) {
            return [$this->ReadAttributeInteger('SunriseSeconds'), $this->ReadAttributeInteger('SunsetSeconds')];
        }
        $ids = $this->sunVariableIds();
        if ($ids === null) {
            return [null, null];
        }
        $sunrise = $this->secondsOfVariable($ids[0]);
        $sunset = $this->secondsOfVariable($ids[1]);
        if ($sunrise !== null && $sunset !== null) {
            $this->WriteAttributeInteger('SunriseSeconds', $sunrise);
            $this->WriteAttributeInteger('SunsetSeconds', $sunset);
            $this->WriteAttributeString('SunDate', $today);
        }
        return [$sunrise, $sunset];
    }

    /** @return array{0: int, 1: int}|null ids of the Sunrise and Sunset variables of the Location control */
    private function sunVariableIds(): ?array
    {
        $instances = IPS_GetInstanceListByModuleID(self::LOCATION_MODULE_GUID);
        if (count($instances) === 0) {
            return null;
        }
        $sunrise = @IPS_GetObjectIDByIdent('Sunrise', $instances[0]);
        $sunset = @IPS_GetObjectIDByIdent('Sunset', $instances[0]);
        return $sunrise && $sunset ? [$sunrise, $sunset] : null;
    }

    private function secondsOfVariable(int $variableId): ?int
    {
        $timestamp = (int) GetValue($variableId);
        return $timestamp > 0 ? $this->secondsOfDay($timestamp) : null;
    }

    private function secondsOfDay(int $timestamp): int
    {
        return (int) date('G', $timestamp) * 3600 + (int) date('i', $timestamp) * 60 + (int) date('s', $timestamp);
    }

    private function slowMinutes(): int
    {
        return max(1, $this->ReadPropertyInteger('SlowMinutes'));
    }

    private function fastMinutes(): int
    {
        return max(1, $this->ReadPropertyInteger('FastMinutes'));
    }
}
