<?php

namespace EvoSC\Modules\EliminationChamber;

use EvoSC\Interfaces\ModuleInterface;
use EvoSC\Classes\Module;
use EvoSC\Models\Player;
use EvoSC\Classes\ChatCommand;
use EvoSC\Classes\Hook;
use EvoSC\Classes\Server;
use EvoSC\Classes\Log;
use EvoSC\Models\AccessRight;
use EvoSC\Controllers\ConfigController;
use EvoSC\Classes\Exchange;
use EvoSC\Classes\RestClient;
use EvoSC\Modules\MxDownload\MxDownload;
use EvoSC\Classes\DB;
use EvoSC\Models\Map;
use EvoSC\Classes\Template;
use EvoSC\Classes\ManiaLinkEvent;
use EvoSC\Classes\Timer;

class EliminationChamber extends Module implements ModuleInterface
{
    /** @var array<string,int> */
    private static array $lives = [];
    /** @var array<int,string> */
    private static array $finishOrder = [];
    /** @var array<string,bool> */
    private static array $safeThisRound = [];
    /** @var array<string,bool> Safe flags across maps until an elimination happens */
    private static array $safeThisCycle = [];
    private static bool $mapActive = false;
    private static bool $enabled = false;
    private static int $startingLives = 3;
    private static string $goal = 'bronze'; // author|gold|silver|bronze|finish
    /**
     * Variant behavior:
     * - 'default': first player to reach target is safe and the map skips immediately (current behavior)
     * - 'variant2': the map continues; each player reaching target becomes safe; when only 1 player remains unsafe, they lose a life, then the map skips
     */
    private static string $variant = 'default';
    private static ?int $prefetchedMxId = null;
    private static bool $prefetching = false;
    /** @var array<string,string> map UID (or filename fallback) when player disconnected */
    private static array $leftOnMapUid = [];
    // Variant3: finish window settings/state
    private static int $finishWindowSeconds = 30;
    private static bool $countdownActive = false;
    private static int $countdownEndsAt = 0; // unix timestamp
    // TMX tag filtering (session-only)
    /** @var array<int> */
    private static array $selectedTagIds = [];
    /** @var array<int,array{ID:int,Name:string,Color:string}> */
    private static array $tmxTags = [];
    private static int $tmxTagsFetchedAt = 0;
    // Simple scroll offset for tag list (in rows)
    private static int $tagsScrollOffset = 0;
    // Optional TMX filter: maximum author time in milliseconds (0 = disabled)
    private static int $authorTimeMaxMs = 0;

    public static function start(string $mode, bool $isBoot = false)
    {
        // Register access-right and chat commands (admin only)
        AccessRight::add('elimination_manage', 'Start/stop Elimination Chamber mode.');
        ChatCommand::add('//elim', [self::class, 'cmdEnable'], 'Start Elimination Chamber mode.', 'elimination_manage')
            ->addAlias('//elimination')
            ->addAlias('//elimstart');
        ChatCommand::add('//stopelim', [self::class, 'cmdDisable'], 'Stop Elimination Chamber mode.', 'elimination_manage')
            ->addAlias('//elimstop');
        ChatCommand::add('//elimstatus', [self::class, 'cmdStatus'], 'Show current Elimination Chamber status.', 'elimination_manage');
        ChatCommand::add('//elimgoal', [self::class, 'cmdSetGoal'], 'Set goal: author|gold|silver|bronze|finish', 'elimination_manage');
        ChatCommand::add('//elimrandmx', [self::class, 'cmdAddRandomMx'], 'Download and add a random map from MX/TMX', 'elimination_manage');
        ChatCommand::add('//elimnext', [self::class, 'cmdNext'], 'Advance to a freshly fetched random MX map', 'elimination_manage');
        ChatCommand::add('//elimpanel', [self::class, 'cmdAdminPanel'], 'Open Elimination Chamber admin panel.', 'elimination_manage');

        // Optional: auto-enable on boot if configured
        try {
            $autoEnable = (bool)(config('elimination.General.auto_enable') ?? false);
            if ($autoEnable) {
                self::enable(false);
            }
        } catch (\Throwable $e) {
            // ignore missing config on boot
        }
    }

    /** Get TMX tags (TM2020). Cached for 60 minutes. */
    private static function getTmxTags(): array
    {
        if (isManiaPlanet()) {
            return [];
        }
        $now = time();
        if (empty(self::$tmxTags) || ($now - self::$tmxTagsFetchedAt) > 3600) {
            self::refreshTmxTags();
        }
        return self::$tmxTags;
    }

    /** Refresh TMX tag cache from API. */
    private static function refreshTmxTags(): void
    {
        try {
            if (isManiaPlanet()) { return; }
            $url = Exchange::TRACKMANIA_MX_API_URL . '/api/meta/tags';
            $res = RestClient::get($url, ['timeout' => 5]);
            if ($res->getStatusCode() !== 200) {
                return;
            }
            $data = json_decode($res->getBody()->getContents(), true);
            if (is_array($data)) {
                // Normalize each item to expected keys
                $norm = [];
                foreach ($data as $it) {
                    $id = isset($it['ID']) ? (int)$it['ID'] : (isset($it['Id']) ? (int)$it['Id'] : null);
                    $name = isset($it['Name']) ? (string)$it['Name'] : (isset($it['name']) ? (string)$it['name'] : '');
                    $color = isset($it['Color']) ? (string)$it['Color'] : (isset($it['color']) ? (string)$it['color'] : '');
                    if ($id !== null) {
                        $norm[] = ['ID' => $id, 'Name' => $name, 'Color' => $color];
                    }
                }
                self::$tmxTags = $norm;
                self::$tmxTagsFetchedAt = time();
            }
        } catch (\Throwable $e) {
            // ignore tag refresh errors
        }
    }

    /** Toggle selection of a TMX tag id (session-only). */
    public static function onAdminTagToggle(Player $player, string $id = null): void
    {
        $tagId = (int)($id ?? 0);
        if ($tagId <= 0) { return; }
        $current = [];
        foreach (self::$selectedTagIds as $v) { $current[(int)$v] = true; }
        if (isset($current[$tagId])) {
            unset($current[$tagId]);
        } else {
            $current[$tagId] = true;
        }
        self::$selectedTagIds = array_map('intval', array_keys($current));
        // After changing selection, force prefetch to respect filters
        self::prefetchRandomMxId(true);
        self::showAdminPanel($player);
    }

    /** Set TMX author time maximum filter in ms (0 disables). */
    public static function onAdminSetAuthorTimeMax(Player $player, string $ms = null): void
    {
        $val = (int)($ms ?? 0);
        if ($val < 0) { $val = 0; }
        self::$authorTimeMaxMs = $val;
        // Force-refresh prefetch to reflect new filter immediately
        self::prefetchRandomMxId(true);
        self::showAdminPanel($player);
    }

    /** Clear all selected tags. */
    public static function onAdminTagClear(Player $player): void
    {
        self::$selectedTagIds = [];
        self::prefetchRandomMxId(true);
        self::showAdminPanel($player);
    }

    /** Scroll tag list up/down. */
    public static function onAdminTagScroll(Player $player, string $dir = null): void
    {
        $dir = strtolower(trim((string)$dir));
        $visibleRows = 3; // how many rows visible in UI
        $perRow = 6; // chips per row
        $total = count(self::getTmxTags());
        $maxRows = (int)ceil($total / max(1, $perRow));
        if ($dir === 'up') {
            self::$tagsScrollOffset = max(0, self::$tagsScrollOffset - 1);
        } elseif ($dir === 'down') {
            $maxOffset = max(0, $maxRows - $visibleRows);
            self::$tagsScrollOffset = min($maxOffset, self::$tagsScrollOffset + 1);
        }
        self::showAdminPanel($player);
    }

    /**
     * Debug: show raw config keys loaded for this module.
     */
    public static function cmdDebug(Player $player): void
    {
        try {
            $raw = ConfigController::getConfig('elimination', true);
            $keys = is_object($raw) ? array_keys(get_object_vars($raw)) : (is_array($raw) ? array_keys($raw) : []);
            infoMessage('Elimination raw config keys: ', secondary(implode(', ', $keys)))->send($player);
        } catch (\Throwable $e) {
            dangerMessage('Failed to read raw config: ', secondary($e->getMessage()))->send($player);
        }
    }

    /**
     * Enable the Elimination Chamber mode (idempotent).
     */
    private static function enable(bool $announce = true): void
    {
        if (self::$enabled) {
            return;
        }

        // Load configuration
        try {
            $cfgLives = config('elimination.General.lives');
            if (is_numeric($cfgLives) && (int)$cfgLives > 0) {
                self::$startingLives = (int)$cfgLives;
            }
            $cfgGoal = config('elimination.General.goal');
            if (is_string($cfgGoal) && $cfgGoal !== '') {
                self::$goal = strtolower($cfgGoal);
            }
            $cfgVariant = config('elimination.General.variant');
            if (is_string($cfgVariant) && in_array(strtolower($cfgVariant), ['default','variant2','variant3'], true)) {
                self::$variant = strtolower($cfgVariant);
            }
            $cfgWindow = config('elimination.General.finish_window_seconds');
            if (is_numeric($cfgWindow) && (int)$cfgWindow > 0) {
                self::$finishWindowSeconds = (int)$cfgWindow;
            }
        } catch (\Throwable $e) {
            // keep defaults
        }

        // Lifecycle hooks
        Hook::add('BeginMatch', [self::class, 'beginMatch']);
        Hook::add('BeginMap', [self::class, 'beginMap']);

        // Player events
        Hook::add('PlayerConnect', [self::class, 'onPlayerConnect']);
        Hook::add('PlayerDisconnect', [self::class, 'onPlayerDisconnect']);
        Hook::add('PlayerFinish', [self::class, 'onPlayerFinish']);

        // Register ManiaLink events for admin panel
        ManiaLinkEvent::add('elim.admin.open', [self::class, 'onAdminOpen'], 'elimination_manage');
        ManiaLinkEvent::add('elim.admin.close', [self::class, 'onAdminClose'], 'elimination_manage');
        ManiaLinkEvent::add('elim.admin.setgoal', [self::class, 'onAdminSetGoal'], 'elimination_manage');
        ManiaLinkEvent::add('elim.admin.setvariant', [self::class, 'onAdminSetVariant'], 'elimination_manage');
        ManiaLinkEvent::add('elim.admin.setwindow', [self::class, 'onAdminSetWindow'], 'elimination_manage');
        // Tag filter controls
        ManiaLinkEvent::add('elim.admin.tagtoggle', [self::class, 'onAdminTagToggle'], 'elimination_manage');
        ManiaLinkEvent::add('elim.admin.tagclear', [self::class, 'onAdminTagClear'], 'elimination_manage');
        ManiaLinkEvent::add('elim.admin.tagscroll', [self::class, 'onAdminTagScroll'], 'elimination_manage');
        // Author time max filter control
        ManiaLinkEvent::add('elim.admin.setauthortimemax', [self::class, 'onAdminSetAuthorTimeMax'], 'elimination_manage');

        self::$enabled = true;

        // Initialize immediately for current match
        self::beginMatch();
        // Prefetch a random MX id for the first round
        self::prefetchRandomMxId();
        // Ensure current map becomes active immediately
        self::$mapActive = true;
        // Show UI
        self::renderWidgetAll();
        // Announce current map target as well
        $target = self::getTargetMs();
        if (strtolower(self::$goal) === 'finish') {
            $label = 'FINISH';
            if (self::$variant === 'variant2') {
                self::announce("Current map target: " . secondary($label) . ". Finish the map to be safe. Round continues until only one player remains unsafe; that player loses a life, then we skip.");
            } elseif (self::$variant === 'variant3') {
                self::announce("Current map target: " . secondary($label) . ". First finisher starts a " . secondary((string)self::$finishWindowSeconds) . "s finish window; players who don't finish in time lose a life and we skip.");
            } else {
                self::announce("Current map target: " . secondary($label) . ". First to finish is safe and we skip the map.");
            }
        } elseif ($target > 0) {
            $label = strtoupper(self::$goal);
            if ($label === 'CUSTOM') { $label = 'GOAL'; }
            if (self::$variant === 'variant2') {
                self::announce("Current map target: reach " . secondary($label) . " time (" . secondary(self::formatMs($target)) . ") to be safe. Round continues until only one player remains unsafe; that player loses a life, then we skip.");
            } elseif (self::$variant === 'variant3') {
                self::announce("Current map target: reach " . secondary($label) . " time (" . secondary(self::formatMs($target)) . "). First finisher starts a " . secondary((string)self::$finishWindowSeconds) . "s window; players who don't finish in time lose a life and we skip.");
            } else {
                self::announce("Current map target: reach " . secondary($label) . " time (" . secondary(self::formatMs($target)) . ") to be safe. First to reach goal skips map.");
            }
        }
        if ($announce) {
            self::announce('Elimination Chamber has been enabled by admin.');
        }
    }

    /**
     * Disable the mode and remove hooks (idempotent).
     */
    private static function disable(bool $announce = true): void
    {
        if (!self::$enabled) {
            return;
        }

        // Remove hooks
        try { Hook::remove('BeginMatch', [self::class, 'beginMatch']); } catch (\Throwable $e) {}
        try { Hook::remove('BeginMap', [self::class, 'beginMap']); } catch (\Throwable $e) {}
        try { Hook::remove('PlayerConnect', [self::class, 'onPlayerConnect']); } catch (\Throwable $e) {}
        try { Hook::remove('PlayerFinish', [self::class, 'onPlayerFinish']); } catch (\Throwable $e) {}

        self::$enabled = false;

        // Reset internal state
        self::declareWinnerAndReset();
        self::$mapActive = false;

        // Hide UI
        try { Template::hideAll('EliminationChamber.widget'); } catch (\Throwable $e) {}
        try { Template::hideAll('EliminationChamber.admin'); } catch (\Throwable $e) {}
        try { Template::hideAll('EliminationChamber.countdown'); } catch (\Throwable $e) {}

        if ($announce) {
            self::announce('Elimination Chamber has been disabled by admin.');
        }
    }

    /**
     * Chat command: enable the mode.
     */
    public static function cmdEnable(Player $player): void
    {
        if (self::$enabled) {
            infoMessage('Elimination Chamber is already active.')->send($player);
            return;
        }
        self::enable();
    }

    /**
     * Chat command: disable the mode.
     */
    public static function cmdDisable(Player $player): void
    {
        if (!self::$enabled) {
            infoMessage('Elimination Chamber is not active.')->send($player);
            return;
        }
        self::disable();
    }

    /** Chat command: open admin panel. */
    public static function cmdAdminPanel(Player $player): void
    {
        self::showAdminPanel($player);
    }

    /**
     * Chat command: show current status (goal and target time).
     */
    public static function cmdStatus(Player $player): void
    {
        $label = strtoupper(self::$goal) === 'CUSTOM' ? 'GOAL' : strtoupper(self::$goal);
        $target = self::getTargetMs();
        $targetText = $target > 0 ? self::formatMs($target) : 'n/a';
        $state = self::$enabled ? 'enabled' : 'disabled';
        infoMessage('Elimination Chamber is ', secondary($state), '. Goal: ', secondary($label), ', Target: ', secondary($targetText), '. Lives: ', secondary((string)self::$startingLives))->send($player);
    }

    /**
     * Chat command: set goal and persist to config.
     */
    public static function cmdSetGoal(Player $player, $cmd, string $goal = null): void
    {
        if ($goal === null) {
            warningMessage('Usage: ', secondary('//elimgoal <author|gold|silver|bronze|finish>'))->send($player);
            return;
        }

        $goal = strtolower($goal);
        $allowed = ['author','gold','silver','bronze','finish'];
        if (!in_array($goal, $allowed, true)) {
            warningMessage('Invalid goal. Allowed: ', secondary(implode(', ', $allowed)))->send($player);
            return;
        }

        self::$goal = $goal;
        try { ConfigController::saveConfig('elimination.General.goal', $goal); } catch (\Throwable $e) {}
        $label = strtoupper(self::$goal);
        $target = self::getTargetMs();
        infoMessage('Set Elimination goal to ', secondary($label), '. Target now: ', secondary($target > 0 ? self::formatMs($target) : 'n/a'))
            ->sendAdmin();
    }

    /**
     * Chat command: fetch a random map from MX/TMX and add it using MxDownload.
     */
    public static function cmdAddRandomMx(Player $player): void
    {
        try {
            $mxId = self::fetchRandomMxId();
            if (!$mxId) {
                warningMessage('Failed to fetch a random map from MX/TMX.')->send($player);
                return;
            }

            infoMessage('Fetching random MX map with id ', secondary((string)$mxId), '...')->send($player);
            MxDownload::addMap($player, $mxId);
        } catch (\Throwable $e) {
            Log::error('[EliminationChamber] Random MX add failed: ' . $e->getMessage());
            dangerMessage('Failed to add random MX map: ', secondary($e->getMessage()))->send($player);
        }
    }

    /**
     * Initialize or reset state at match start.
     */
    public static function beginMatch()
    {
        // Do not reset lives between maps. Only seed on first init.
        $firstInit = empty(self::$lives);
        if ($firstInit) {
            self::seedPlayers();
            self::announce("Elimination Chamber started. Each player has " . secondary((string)self::$startingLives) . " lives. Last finisher loses a life.");
            // Prefetch for the upcoming map
            self::prefetchRandomMxId();
        }
        // Note: keep self::$safeThisCycle intact across maps until an elimination happens
        // Update UI
        self::renderWidgetAll();
    }

    /**
     * Reset per-round state at map start.
     */
    public static function beginMap()
    {
        self::$finishOrder = [];
        self::$safeThisRound = [];
        self::$mapActive = true;
        self::cancelFinishWindow();
        // Prefetch a map id for the next round so it's ready
        self::prefetchRandomMxId();
        // Update UI
        self::renderWidgetAll();
        // Announce goal target
        $target = self::getTargetMs();
        $label = strtoupper(self::$goal);
        if ($label === 'CUSTOM') { $label = 'GOAL'; }
        if (strtolower(self::$goal) === 'finish') {
            if (self::$variant === 'variant2') {
                self::announce("New map: " . secondary('FINISH') . ". Finish the map to be safe. Round continues until only one player remains unsafe; that player loses a life, then we skip.");
            } elseif (self::$variant === 'variant3') {
                self::announce("New map: " . secondary('FINISH') . ". First finisher starts a " . secondary((string)self::$finishWindowSeconds) . "s finish window; players who don't finish in time lose a life and we skip.");
            } else {
                self::announce("New map: " . secondary('FINISH') . ". First to finish is safe and we skip the map.");
            }
        } else {
            if (self::$variant === 'variant2') {
                self::announce("New map: reach " . secondary($label) . " time (" . secondary(self::formatMs($target)) . ") to be safe. Round continues until only one player remains unsafe; that player loses a life, then we skip.");
            } elseif (self::$variant === 'variant3') {
                self::announce("New map: reach " . secondary($label) . " time (" . secondary(self::formatMs($target)) . "). First finisher starts a " . secondary((string)self::$finishWindowSeconds) . "s window; players who don't finish in time lose a life and we skip.");
            } else {
                self::announce("New map: reach " . secondary($label) . " time (" . secondary(self::formatMs($target)) . ") to be safe. First to reach goal skips map.");
            }
        }
    }

    /**
     * Ensure connecting players are part of the game with starting lives if new.
     */
    public static function onPlayerConnect(Player $player)
    {
        $login = $player->Login;
        if (!isset(self::$lives[$login])) {
            self::assignJoinLives($login);
            self::renderWidgetAll();
        } else {
            // Existing player rejoined: if they left on a previous map, deduct a life once
            $currentUid = self::getCurrentMapUid();
            $leftUid = self::$leftOnMapUid[$login] ?? null;
            if ($leftUid !== null) {
                unset(self::$leftOnMapUid[$login]); // one-shot marker
                if ($currentUid !== null && $leftUid !== $currentUid) {
                    if ((self::$lives[$login] ?? 0) > 0) {
                        self::$lives[$login] = max(0, self::$lives[$login] - 1);
                        warningMessage(secondary($player), ' missed a round and loses a life. Lives left: ', secondary((string)self::$lives[$login]))->sendAll();
                        if (self::$lives[$login] === 0) {
                            try { Server::forceSpectator($login, Server::FORCE_TO_SPECTATORS); } catch (\Throwable $e) {}
                            dangerMessage(secondary($player), ' has been eliminated!')->sendAll();
                        }
                        // Update UI and check for winner condition
                        self::renderWidgetAll();
                        $aliveCount = count(self::getOnlineAliveLogins());
                        if ($aliveCount <= 1) {
                            self::declareWinnerAndReset();
                        }
                    }
                }
            }
        }
        // Always send the widget to the connecting player so they see it immediately
        self::renderWidgetFor($player);
        // If finish window is active, also show the countdown widget and sync current seconds
        if (self::$countdownActive) {
            try { Template::show($player, 'EliminationChamber.countdown'); } catch (\Throwable $e) {}
            $remaining = max(0, self::$countdownEndsAt - time());
            try { Template::show($player, 'EliminationChamber.update-countdown', ['seconds' => $remaining]); } catch (\Throwable $e) {}
        }
    }

    /** Refresh UI when a player disconnects. Lives are kept to allow rejoin. */
    public static function onPlayerDisconnect(Player $player): void
    {
        // Mark the map they left on; used to decide if a life is deducted on reconnect
        try {
            $uid = self::getCurrentMapUid();
            if ($uid !== null) {
                self::$leftOnMapUid[$player->Login] = $uid;
            }
        } catch (\Throwable $e) {}
        // Keep lives state for fairness; just refresh UI for remaining players
        self::renderWidgetAll();
    }

    /**
     * Track finish order and mark player safe for the current round.
     */
    public static function onPlayerFinish(Player $player, int $time)
    {
        if (!self::$mapActive) {
            return;
        }

        $login = $player->Login;
        $timeMs = $time;

        // Determine target and check if player reached it this map
        $target = self::getTargetMs();
        $isFinishGoal = strtolower(self::$goal) === 'finish';
        $reached = ($timeMs > 0) && (($target > 0 && $timeMs <= $target) || $isFinishGoal);
        if ($reached) {
            if (!isset(self::$safeThisCycle[$login]) && (self::$lives[$login] ?? 0) > 0) {
                self::$safeThisCycle[$login] = true;
                self::$finishOrder[] = $login;

                $goalLabel = $isFinishGoal ? 'FINISH' : (strtoupper(self::$goal) === 'CUSTOM' ? 'GOAL' : strtoupper(self::$goal));
                if (self::$variant === 'variant2') {
                    if ($isFinishGoal) {
                        successMessage(secondary(player($login)), ' finished and is SAFE.')->sendAll();
                    } else {
                        successMessage(secondary(player($login)), ' reached ', secondary($goalLabel), ' (', secondary(self::formatMs($target)), ') and is SAFE.')->sendAll();
                    }

                    // After granting safety, check group state
                    $alive = self::getOnlineAliveLogins();
                    $notSafe = array_values(array_filter($alive, fn($lg) => !(self::$safeThisCycle[$lg] ?? false)));

                    if (count($notSafe) === 1) {
                        // One player remains unsafe: they lose a life, then skip map
                        $loserLogin = $notSafe[0];
                        self::$lives[$loserLogin] = max(0, (self::$lives[$loserLogin] ?? self::$startingLives) - 1);
                        $loser = player($loserLogin);
                        warningMessage(secondary($loser), ' loses a life. Lives left: ', secondary((string)self::$lives[$loserLogin]))->sendAll();
                        if (self::$lives[$loserLogin] === 0) {
                            try { Server::forceSpectator($loserLogin, Server::FORCE_TO_SPECTATORS); } catch (\Throwable $e) {}
                            dangerMessage(secondary($loser), ' has been eliminated!')->sendAll();
                        }

                        // Update UI and check for winner
                        self::renderWidgetAll();
                        $aliveCount = count(self::getOnlineAliveLogins());
                        if ($aliveCount <= 1) {
                            self::declareWinnerAndReset();
                            return;
                        }

                        // Prepare next round: reset cycle markers
                        self::$safeThisCycle = [];
                        self::$finishOrder = [];

                        // Skip to next map now that elimination occurred
                        self::$mapActive = false;
                        if (!self::addPrefetchedMxMapAsNext($player)) {
                            self::queueRandomNextMapAndAdvance();
                        } else {
                            self::advanceToNextAndRemoveCurrent();
                        }
                        return;
                    } elseif (count($notSafe) === 0) {
                        // Everyone reached the goal: no elimination, but advance to keep flow
                        infoMessage('All players are SAFE this round. No elimination. Advancing to next map.')->sendAll();
                        self::$safeThisCycle = [];
                        self::$finishOrder = [];
                        self::$mapActive = false;
                        if (!self::addPrefetchedMxMapAsNext($player)) {
                            self::queueRandomNextMapAndAdvance();
                        } else {
                            self::advanceToNextAndRemoveCurrent();
                        }
                        return;
                    }
                    // Otherwise, continue the map
                } elseif (self::$variant === 'variant3') {
                    // First finisher starts a countdown window. Others finishing within window become safe.
                    if (!self::$countdownActive) {
                        self::startFinishWindow();
                        infoMessage(secondary(player($login)), ' started the finish window: ', secondary((string)self::$finishWindowSeconds), 's remaining.')->sendAll();
                    } else {
                        successMessage(secondary(player($login)), ' finished within the window and is SAFE.')->sendAll();
                    }
                    // After each safe, if everyone is safe -> advance without elimination
                    $alive = self::getOnlineAliveLogins();
                    $notSafe = array_values(array_filter($alive, fn($lg) => !(self::$safeThisCycle[$lg] ?? false)));
                    if (empty($notSafe)) {
                        infoMessage('All players finished within the window. No elimination. Advancing to next map.')->sendAll();
                        self::cancelFinishWindow();
                        self::$safeThisCycle = [];
                        self::$finishOrder = [];
                        self::$mapActive = false;
                        if (!self::addPrefetchedMxMapAsNext($player)) {
                            self::queueRandomNextMapAndAdvance();
                        } else {
                            self::advanceToNextAndRemoveCurrent();
                        }
                        return;
                    }
                    // Do not skip immediately; window will handle penalties and skipping
                } else {
                    if ($isFinishGoal) {
                        successMessage(secondary(player($login)), ' finished and is SAFE. Skipping map...')->sendAll();
                    } else {
                        successMessage(secondary(player($login)), ' reached ', secondary($goalLabel), ' (', secondary(self::formatMs($target)), ') and is SAFE. Skipping map...')->sendAll();
                    }
                    // Immediately skip to a new map; lock this map to avoid concurrent safes
                    self::$mapActive = false;
                    // If we have a prefetched MX id, try to add and select it for next map
                    if (!self::addPrefetchedMxMapAsNext($player)) {
                        // Fallback: switch to a random existing map
                        self::queueRandomNextMapAndAdvance();
                    } else {
                        // Successfully selected our prepared map, just advance
                        self::advanceToNextAndRemoveCurrent();
                    }

                    // After granting safety, check if only one alive remains not safe in this cycle
                    $alive = self::getOnlineAliveLogins();
                    $notSafe = array_values(array_filter($alive, fn($lg) => !(self::$safeThisCycle[$lg] ?? false)));
                    if (count($notSafe) === 1) {
                        $loserLogin = $notSafe[0];
                        self::$lives[$loserLogin] = max(0, (self::$lives[$loserLogin] ?? self::$startingLives) - 1);
                        $loser = player($loserLogin);
                        warningMessage(secondary($loser), ' loses a life. Lives left: ', secondary((string)self::$lives[$loserLogin]))->sendAll();
                        if (self::$lives[$loserLogin] === 0) {
                            try { Server::forceSpectator($loserLogin, Server::FORCE_TO_SPECTATORS); } catch (\Throwable $e) {}
                            dangerMessage(secondary($loser), ' has been eliminated!')->sendAll();
                        }

                        // Update UI after life change
                        self::renderWidgetAll();

                        // Winner check
                        $aliveCount = count(self::getOnlineAliveLogins());
                        if ($aliveCount <= 1) {
                            self::declareWinnerAndReset();
                            return;
                        }

                        // Reset cycle: all players are back in
                        self::$safeThisCycle = [];
                        self::$finishOrder = [];
                    }
                }
            }
        } elseif ($timeMs > 0 && $target > 0 && !$isFinishGoal) {
            // Provide personal feedback if target was missed
            $delta = $timeMs - $target;
            $label = strtoupper(self::$goal) === 'CUSTOM' ? 'GOAL' : strtoupper(self::$goal);
            infoMessage('You missed the ', secondary($label), ' time (', secondary(self::formatMs($target)), '). Your time: ', secondary(self::formatMs($timeMs)), ' (+', secondary(self::formatMs($delta)), ').')->send($player);
        }
    }

    /** Start variant3 finish window (countdown + deadline). */
    private static function startFinishWindow(): void
    {
        self::$countdownActive = true;
        self::$countdownEndsAt = time() + self::$finishWindowSeconds;
        // Repeating timer to update countdown UI every second
        try { Timer::destroy('elim.countdown.tick'); } catch (\Throwable $e) {}
        Timer::create('elim.countdown.tick', [self::class, 'updateCountdownUi'], '1s', true);
        // One-shot timer to end window
        try { Timer::destroy('elim.countdown.deadline'); } catch (\Throwable $e) {}
        Timer::create('elim.countdown.deadline', [self::class, 'onFinishWindowElapsed'], self::$finishWindowSeconds . 's', false);
        // Show the countdown widget once; subsequent updates are via update-countdown ML
        try { Template::showAll('EliminationChamber.countdown'); } catch (\Throwable $e) {}
        self::updateCountdownUi();
    }

    /** Cancel finish window and hide countdown UI. */
    private static function cancelFinishWindow(): void
    {
        self::$countdownActive = false;
        self::$countdownEndsAt = 0;
        try { Timer::destroy('elim.countdown.tick'); } catch (\Throwable $e) {}
        try { Timer::destroy('elim.countdown.deadline'); } catch (\Throwable $e) {}
        try { Template::hideAll('EliminationChamber.countdown'); } catch (\Throwable $e) {}
    }

    /** Update countdown UI each second. */
    public static function updateCountdownUi(): void
    {
        if (!self::$countdownActive) { return; }
        $remaining = max(0, self::$countdownEndsAt - time());
        try {
            Template::showAll('EliminationChamber.update-countdown', ['seconds' => $remaining]);
        } catch (\Throwable $e) {}
        if ($remaining <= 0) {
            self::cancelFinishWindow();
        }
    }

    /** When the finish window elapses: penalize all not finished players and skip map. */
    public static function onFinishWindowElapsed(): void
    {
        if (!self::$mapActive) { return; }
        self::$countdownActive = false;
        try { Template::hideAll('EliminationChamber.countdown'); } catch (\Throwable $e) {}
        // Determine who is not safe
        $alive = self::getOnlineAliveLogins();
        $notSafe = array_values(array_filter($alive, fn($lg) => !(self::$safeThisCycle[$lg] ?? false)));
        if (!empty($notSafe)) {
            foreach ($notSafe as $loserLogin) {
                self::$lives[$loserLogin] = max(0, (self::$lives[$loserLogin] ?? self::$startingLives) - 1);
                $loser = player($loserLogin);
                warningMessage(secondary($loser), ' did not finish in time and loses a life. Lives left: ', secondary((string)self::$lives[$loserLogin]))->sendAll();
                if (self::$lives[$loserLogin] === 0) {
                    try { Server::forceSpectator($loserLogin, Server::FORCE_TO_SPECTATORS); } catch (\Throwable $e) {}
                    dangerMessage(secondary($loser), ' has been eliminated!')->sendAll();
                }
            }
            // Update UI and check for winner
            self::renderWidgetAll();
            $aliveCount = count(self::getOnlineAliveLogins());
            if ($aliveCount <= 1) {
                self::declareWinnerAndReset();
                return;
            }
        } else {
            infoMessage('All players finished within the window. No elimination.')->sendAll();
        }
        // Reset cycle and advance map
        self::$safeThisCycle = [];
        self::$finishOrder = [];
        self::$mapActive = false;
        // Choose next map
        $by = null;
        try { $by = serverPlayer(); } catch (\Throwable $e) {}
        if (!self::addPrefetchedMxMapAsNext($by ?: new Player())) {
            self::queueRandomNextMapAndAdvance();
        } else {
            self::advanceToNextAndRemoveCurrent();
        }
    }

    private static function queueRandomNextMapAndAdvance(): void
    {
        try {
            // Remember current map to remove it after switching
            $current = Server::getCurrentMapInfo();

            // Build a pool excluding the current map fileName
            $maps = Server::getMapList();
            if (empty($maps)) {
                return;
            }

            $pool = [];
            $currentFile = $current->fileName ?? null;
            foreach ($maps as $m) {
                $fn = $m->fileName ?? null;
                if ($fn && $fn !== $currentFile) {
                    $pool[] = $m;
                }
            }

            // If there are alternatives, pick from them; otherwise, fall back to any
            $candidates = !empty($pool) ? $pool : $maps;
            $pick = $candidates[array_rand($candidates)];
            $pickFile = $pick->fileName ?? null;
            if ($pickFile) {
                Server::chooseNextMap($pickFile);
            }

            // Switch to next map
            Server::nextMap();

            // Remove the one we just played
            if ($currentFile) {
                try {
                    Server::removeMap($currentFile);
                } catch (\Throwable $e) {
                    // ignore removal issues
                }
            }
        } catch (\Throwable $e) {
            Log::error('[EliminationChamber] Failed to switch to random map: ' . $e->getMessage());
        }
    }

    /**
     * Fetch a random map id from MX/TMX public API.
     * Returns the MX TrackID on success, or null on failure.
     */
    private static function fetchRandomMxId(): ?int
    {
        try {
            // Build endpoint depending on game, include required fields parameter
            if (isManiaPlanet()) {
                // ManiaExchange API (TM2): uses TrackID
                $fields = rawurlencode('TrackID,Length,MapType,Medals.Author,Style,Tags');
                $url = Exchange::MANIAPLANET_MX_API_URL . '/maps?random=1&limit=1&fields=' . $fields;
            } else {
                // TrackmaniaExchange API (TM2020): uses MapId
                $fields = rawurlencode('MapId,Length,MapType,Medals.Author,Style,Tags');
                $url = Exchange::TRACKMANIA_MX_API_URL . '/api/maps?random=1&count=1&fields=' . $fields;
                // Apply tag filters if any are selected (TM2020)
                if (!empty(self::$selectedTagIds)) {
                    // TMX tag filter uses `tag=` (comma-separated ids accepted)
                    $url .= '&tag=' . rawurlencode(implode(',', array_map('intval', self::$selectedTagIds)));
                }
                // Apply optional author time max if set (>0)
                if (self::$authorTimeMaxMs > 0) {
                    $url .= '&authortimemax=' . (string)self::$authorTimeMaxMs;
                }
            }

            $res = RestClient::get($url, ['timeout' => 5]);
            if ($res->getStatusCode() !== 200) {
                Log::write('[EliminationChamber] MX random request failed: ' . $res->getReasonPhrase());
                return null;
            }
            $data = json_decode($res->getBody()->getContents());
            // Support array responses and object responses with a Results array
            $first = null;
            if (is_array($data)) {
                $first = $data[0] ?? null;
            } elseif (is_object($data)) {
                if (isset($data->Results) && is_array($data->Results)) {
                    $first = $data->Results[0] ?? null;
                } else {
                    // Some endpoints may respond with a single object
                    $first = $data;
                }
            }
            if (!$first) { return null; }

            // Prefer new API field, keep legacy fallbacks for safety
            $id = null;
            if (isset($first->MapId)) { $id = (int)$first->MapId; }
            elseif (isset($first->TrackID)) { $id = (int)$first->TrackID; }
            elseif (isset($first->TrackId)) { $id = (int)$first->TrackId; }
            elseif (isset($first->ID)) { $id = (int)$first->ID; }

            if ($id && $id > 0) {
                return $id;
            }
            Log::write('[EliminationChamber] MX random response did not contain a usable id field.');
            return null;
        } catch (\Throwable $e) {
            Log::error('[EliminationChamber] Fetch random MX id failed: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Advance to next map assuming it was already chosen, and remove current map from selection.
     */
    private static function advanceToNextAndRemoveCurrent(): void
    {
        try {
            $current = Server::getCurrentMapInfo();
            $currentFile = $current->fileName ?? null;
            Server::nextMap();
            if ($currentFile) {
                try { Server::removeMap($currentFile); } catch (\Throwable $e) {}
            }
        } catch (\Throwable $e) {
            Log::error('[EliminationChamber] Failed to advance to chosen next map: ' . $e->getMessage());
        }
    }

    /** Build widget data payload. */
    private static function buildWidgetData(): array
    {
        // Players list (alive AND online only)
        $players = [];
        $online = array_flip(self::getOnlineAliveLogins());
        foreach (self::$lives as $login => $lives) {
            if ($lives <= 0) { continue; }
            if (!isset($online[$login])) { continue; }
            try { $p = player($login); } catch (\Throwable $e) { $p = null; }
            $name = $p && !empty($p->NickName) ? $p->NickName : $login;
            $players[] = (object)['name' => $name, 'lives' => $lives];
        }

        // Sort by lives desc, then name
        usort($players, function($a, $b) {
            if ($a->lives === $b->lives) {
                return strcasecmp($a->name, $b->name);
            }
            return $b->lives <=> $a->lives;
        });

        // Additional UI info
        $goalLabel = strtoupper(self::$goal) === 'CUSTOM' ? 'GOAL' : strtoupper(self::$goal);
        $target = self::getTargetMs();
        $targetText = $target > 0 ? self::formatMs($target) : '';
        $variantLabel = (self::$variant === 'variant2') ? 'Variant 2' : ((self::$variant === 'variant3') ? 'Variant 3' : 'Default');

        return compact('players', 'goalLabel', 'targetText', 'variantLabel');
    }

    /** Render or update the Elimination Chamber widget for all players. */
    private static function renderWidgetAll(): void
    {
        try {
            $data = self::buildWidgetData();
            Template::showAll('EliminationChamber.widget', $data);
        } catch (\Throwable $e) {
            // Do not spam logs if template fails
        }
    }

    /** Render the widget for a single player. */
    private static function renderWidgetFor(Player $player): void
    {
        try {
            $data = self::buildWidgetData();
            Template::show($player, 'EliminationChamber.widget', $data);
        } catch (\Throwable $e) {
            // ignore per-player UI issues
        }
    }

    /** Show admin panel UI to an admin. */
    private static function showAdminPanel(Player $player): void
    {
        try {
            $data = [
                'goal' => self::$goal,
                'variant' => self::$variant,
                'finish_window' => self::$finishWindowSeconds,
                // Tag data for template
                'tmx_tags' => self::getTmxTags(),
                'selected_tags' => self::$selectedTagIds,
                'tags_offset' => self::$tagsScrollOffset,
                'author_time_max' => self::$authorTimeMaxMs,
            ];
            Template::show($player, 'EliminationChamber.admin', $data);
        } catch (\Throwable $e) {}
    }

    /** Hide admin panel UI. */
    private static function hideAdminPanel(Player $player): void
    {
        try { Template::hide($player, 'EliminationChamber.admin'); } catch (\Throwable $e) {}
    }

    /** ManiaLink: open admin panel */
    public static function onAdminOpen(Player $player): void
    {
        try { Log::write('[EliminationChamber] onAdminOpen by ' . (string)$player); } catch (\Throwable $e) {}
        self::showAdminPanel($player);
    }

    /** ManiaLink: close admin panel */
    public static function onAdminClose(Player $player): void
    {
        try { Log::write('[EliminationChamber] onAdminClose by ' . (string)$player); } catch (\Throwable $e) {}
        self::hideAdminPanel($player);
    }

    /** ManiaLink: set goal from panel. Receives <goal> as the first arg after Player. */
    public static function onAdminSetGoal(Player $player, string $goal = null): void
    {
        try { Log::write('[EliminationChamber] onAdminSetGoal by ' . (string)$player . ' goal=' . var_export($goal, true)); } catch (\Throwable $e) {}
        $goal = strtolower(trim((string)$goal));
        $allowed = ['author','gold','silver','bronze','finish'];
        if (!in_array($goal, $allowed, true)) {
            warningMessage('Invalid goal.')->send($player);
            return;
        }
        self::$goal = $goal;
        // Persist to config
        try { ConfigController::saveConfig('elimination.General.goal', $goal); } catch (\Throwable $e) { Log::write('[EliminationChamber] Failed to persist goal: ' . $e->getMessage()); }
        // Optional: persist to config if desired in the future
        $label = strtoupper(self::$goal);
        infoMessage('Elimination goal set to ', secondary($label), ' by ', secondary($player))->sendAll();
        // Update UI and re-show panel with updated state
        self::renderWidgetAll();
        self::showAdminPanel($player);
    }

    /** ManiaLink: set variant from panel. Receives <variant> as the first arg after Player. */
    public static function onAdminSetVariant(Player $player, string $variant = null): void
    {
        try { Log::write('[EliminationChamber] onAdminSetVariant by ' . (string)$player . ' variant=' . var_export($variant, true)); } catch (\Throwable $e) {}
        $variant = strtolower(trim((string)$variant));
        if (!in_array($variant, ['default','variant2','variant3'], true)) {
            warningMessage('Invalid variant.')->send($player);
            return;
        }
        self::$variant = $variant;
        // Persist to config
        try { ConfigController::saveConfig('elimination.General.variant', $variant); } catch (\Throwable $e) { Log::write('[EliminationChamber] Failed to persist variant: ' . $e->getMessage()); }
        $label = ($variant === 'variant2') ? 'Variant 2' : (($variant === 'variant3') ? 'Variant 3' : 'Default');
        infoMessage('Elimination variant set to ', secondary($label), ' by ', secondary($player))->sendAll();
        self::renderWidgetAll();
        self::showAdminPanel($player);
    }

    /** ManiaLink: set finish window seconds from panel. Receives <seconds> as first arg. */
    public static function onAdminSetWindow(Player $player, string $seconds = null): void
    {
        $sec = (int)($seconds ?? 0);
        if ($sec <= 0) {
            warningMessage('Invalid window seconds.')->send($player);
            return;
        }
        self::$finishWindowSeconds = $sec;
        try { ConfigController::saveConfig('elimination.General.finish_window_seconds', $sec); } catch (\Throwable $e) { Log::write('[EliminationChamber] Failed to persist finish window: ' . $e->getMessage()); }
        infoMessage('Finish window set to ', secondary((string)$sec), ' seconds by ', secondary($player))->sendAll();
        self::renderWidgetAll();
        self::showAdminPanel($player);
    }

    /** Prefetch and cache a random MX id for upcoming round. Set $force=true to ignore cache and concurrent guard. */
    private static function prefetchRandomMxId(bool $force = false): void
    {
        // Avoid redundant or concurrent prefetch unless forced
        if (!$force && (self::$prefetchedMxId !== null || self::$prefetching)) {
            return;
        }
        self::$prefetching = true;
        try {
            if ($force) { self::$prefetchedMxId = null; }
            $id = self::fetchRandomMxId();
            if ($id && $id > 0) {
                self::$prefetchedMxId = $id;
                Log::write('[EliminationChamber] Prefetched MX id ' . $id);
            }
        } catch (\Throwable $e) {
            // ignore
        } finally {
            self::$prefetching = false;
        }
    }

    /** Admin command: advance to next map using a freshly fetched random MX map (forces new fetch). */
    public static function cmdNext(Player $admin): void
    {
        try {
            infoMessage('Advancing to a new random MX map...')->sendAll();
            // Force a new prefetch to ensure we don't reuse the previous id
            self::prefetchRandomMxId(true);
            // Attempt to add and choose it; fall back to random in selection
            if (!self::addPrefetchedMxMapAsNext($admin)) {
                self::queueRandomNextMapAndAdvance();
            } else {
                self::advanceToNextAndRemoveCurrent();
            }
        } catch (\Throwable $e) {
            Log::error('[EliminationChamber] //elimnext failed: ' . $e->getMessage());
            dangerMessage('Failed to advance: ', secondary($e->getMessage()))->send($admin);
        }
    }

    /**
     * If a prefetched id exists, add the MX map and select it as next.
     * Returns true if next map was successfully chosen.
     */
    private static function addPrefetchedMxMapAsNext(Player $by): bool
    {
        $id = self::$prefetchedMxId;
        if (!$id || $id <= 0) {
            return false;
        }
        try {
            Log::write('[EliminationChamber] Attempting to add MX map id ' . $id);
            MxDownload::addMap($by, $id);

            // Resolve the map filename to choose as next (retry briefly in case of async write)
            $row = null;
            for ($i = 0; $i < 10; $i++) {
                $row = DB::table(Map::TABLE)->where('mx_id', '=', $id)->orderByDesc('id')->first();
                if ($row && !empty($row->filename)) {
                    break;
                }
                usleep(100000); // 100ms
            }
            if (!$row || empty($row->filename)) {
                Log::write('[EliminationChamber] Could not resolve added MX map id ' . $id . ' in DB to choose next.');
                return false;
            }

            Server::chooseNextMap($row->filename);
            Log::write('[EliminationChamber] Chose next map from MX id ' . $id . ' -> ' . $row->filename);

            // Clear and prefetch the next one for the following round
            self::$prefetchedMxId = null;
            self::prefetchRandomMxId();
            return true;
        } catch (\Throwable $e) {
            Log::error('[EliminationChamber] addPrefetchedMxMapAsNext failed: ' . $e->getMessage());
            return false;
        }
    }

    private static function declareWinnerAndReset(): void
    {
        $winnerLogin = null;
        foreach (self::$lives as $login => $l) {
            if ($l > 0) {
                $winnerLogin = $login;
                break;
            }
        }

        if ($winnerLogin) {
            $p = player($winnerLogin);
            successMessage(secondary($p), ' wins the Elimination Chamber!')->sendAll();
        } else {
            infoMessage('Elimination Chamber ended with no winner.')->sendAll();
        }

        // Reset state for potential next match
        self::$lives = [];
        self::$finishOrder = [];
        self::$safeThisRound = [];
        self::$safeThisCycle = [];
        self::$mapActive = false;
    }

    /** Get a robust identifier for the current map (UID preferred, fallback to filename). */
    private static function getCurrentMapUid(): ?string
    {
        try {
            $m = Server::getCurrentMapInfo();
            if (!$m) { return null; }
            // Try common UID fields, then fallback to filename
            $uid = $m->uId ?? ($m->uid ?? ($m->Uid ?? null));
            if (is_string($uid) && $uid !== '') { return $uid; }
            $fn = $m->fileName ?? null;
            return is_string($fn) && $fn !== '' ? $fn : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Helper: get logins of players who are both alive (lives > 0) and currently online.
     * Uses Server::getPlayerList() via onlinePlayers().
     *
     * @return array<int,string>
     */
    private static function getOnlineAliveLogins(): array
    {
        $online = [];
        try {
            foreach (onlinePlayers() as $p) {
                $lg = $p->Login;
                if ((self::$lives[$lg] ?? 0) > 0) {
                    $online[] = $lg;
                }
            }
        } catch (\Throwable $e) {
            // fallback: consider everyone with lives > 0
            foreach (self::$lives as $lg => $l) {
                if ($l > 0) { $online[] = $lg; }
            }
        }
        return $online;
    }

    private static function seedPlayers(): void
    {
        foreach (onlinePlayers() as $p) {
            $login = $p->Login;
            if (!isset(self::$lives[$login])) {
                self::$lives[$login] = self::$startingLives;
            }
        }
    }

    /**
     * Assign fair lives to a newly joining player.
     * Policy: give the minimum lives among currently alive players (or startingLives if none yet).
     */
    private static function assignJoinLives(string $login): void
    {
        $aliveLives = array_values(array_filter(self::$lives, fn($l) => $l > 0));
        $min = !empty($aliveLives) ? min($aliveLives) : self::$startingLives;
        self::$lives[$login] = $min;
    }

    private static function announce(string $msg): void
    {
        infoMessage($msg)->sendAll();
    }

    private static function getTargetMs(): int
    {
        try {
            $info = Server::getCurrentMapInfo();
            switch (strtolower(self::$goal)) {
                case 'author': return (int)($info->authorTime ?? 0);
                case 'gold': return (int)($info->goldTime ?? 0);
                case 'silver': return (int)($info->silverTime ?? 0);
                case 'bronze': return (int)($info->bronzeTime ?? 0);
                case 'finish': return 0; // no time requirement
            }
        } catch (\Throwable $e) {
        }
        return 0;
    }

    private static function formatMs(int $ms): string
    {
        if ($ms <= 0) return '0:00.000';
        $minutes = intdiv($ms, 60000);
        $remainder = $ms % 60000;
        $seconds = intdiv($remainder, 1000);
        $millis = $remainder % 1000;
        return sprintf('%d:%02d.%03d', $minutes, $seconds, $millis);
    }
}
