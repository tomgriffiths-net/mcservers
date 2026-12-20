<?php
/**
 * v19 - A package for controlling minecraft servers.
 */
class mcservers{
    private static $localServerStats = [];
    private static $serverStats = [];
    private static $serverPropertiesCache = [];
    private static $bypassCommunicatorRunRequrement = false;
    private static $consoleBuffers = [];     // server id => the latest console lines: ['lines' => [...], 'first' => number of lines[0], 'legacyCursor' => int]
    private static $backupJobs = [];         // server id => backup job, done one at a time in the order they were asked for
    private static $backupResults = [];      // server id => how its last backup job went
    private static $lastAutoBackupCheck = 0;
    private static $pendingWhitelistSettings = [];
    // Who is online, from the server's own list command, see manager_queryPlayers(). id => ['pending' => null|[...], 'result' => null|[...], 'skipBlankUntil' => float]
    private static $playerQueries = [];
    // backupState.json files as last read or written: path => ['stamp' => size, times and inode (null: no file), 'state' => array,
    // 'checked' => when the file was last looked at], see loadBackupState().
    private static $backupStateCache = [];
    // Backup state values that couldn't be saved yet: id => [key => value], see setAutoBackupState().
    private static $pendingBackupState = [];
    private static $backupStateWaitWarned = [];
    // The backups folder's full path: ['setting' => the backupsPath setting, 'path' => its full path, 'checked' => when].
    private static $backupsRootCache = null;
    // How often (seconds) a backupState.json is looked at for changes made by something else. Only the PC a server is on writes its
    // backupState.json, so in between what this PC knows is used, and a backups folder on a network share (into OneDrive) isn't touched.
    private const BACKUP_STATE_RECHECK = 600;
    private const BACKUP_DAYS = ["mon", "tue", "wed", "thu", "fri", "sat", "sun"];
    // Backup archive types, a backup is [backup name].[type]. 7z is made by default, rar is from older versions (or the backupFormat setting).
    private const BACKUP_TYPES = ["7z", "rar"];
    private static $invalidBackupTimeWarned = [];
    private static $moveWorkerProcs = [];      // move token => the moveWorker process started for it
    private static $isMoveWorker = false;
    private static $lastMoveTick = 0;
    private static $lastOnlineOnlyCheck = 0;
    private static $lastFileError = null;     // Why ensureDir() or writeFileSafely() last failed, for warnings
    //CLI functions
    /**
     * @internal
     */
    public static function init():void{
        $defaultSettings = array(
            "serversPath"            => "mcservers",
            "libraryPath"            => "mcservers/library",
            "mainServers"            => [],
            "autostartMainServers"   => true,
            "backupsPath"            => "mcserverbackups",
            "hideServerStdx"         => true,
            "openServersInNewWindow" => false,
            "logServerMessages"      => true,
            // New backups are 7z archives, "rar" makes them RAR archives (needs RAR that can create them, see e_rar::canCreate()).
            // Backups of either kind can always be listed, restored and deleted.
            "backupFormat"           => "7z"
        );
        foreach($defaultSettings as $settingName => $settingValue){
            settings::set($settingName, $settingValue, false);
        }
        
        // e_java asks to install Java at startup (it initialises first as a dependency),
        // and each server installs the version it needs when it is created or updated.
        if(!e_java::installed()){
            mklog(2, 'Java is not installed, Minecraft servers cannot start until it is');
        }

        self::checkJavaVersionsOfOldServers();
        self::addAutoBackupSettingsToOldServers();
    }
    /**
     * Gives servers made before automatic backups existed the default autoBackup settings, so they can be seen and changed in mcserversInfo.json.
     */
    private static function addAutoBackupSettingsToOldServers():void{
        $servers = self::allServers();
        if(!is_array($servers)){
            return;
        }

        $added = 0;
        foreach($servers as $id){
            $serverData = self::serverInfo($id);
            if(!is_array($serverData) || array_key_exists('autoBackup', $serverData)){
                continue;
            }

            $serverData['autoBackup'] = self::autoBackupDefaults();
            if(!self::setServerInfo($id, $serverData)){
                mklog(2, "Failed to add the autoBackup settings to server " . $id);
                continue;
            }
            $added++;
        }

        if($added){
            $defaults = self::autoBackupDefaults();
            mklog(1, "Turned on daily automatic backups at " . $defaults['time'] . " for " . $added . " server" . ($added === 1 ? "" : "s") . ", change autoBackup in a server's mcserversInfo.json to change or turn them off");
        }
    }
    /**
     * Works out which Java servers made before exactJavaVersion existed should run on, once for each server.
     */
    private static function checkJavaVersionsOfOldServers():void{
        $servers = self::allServers();
        if(!is_array($servers)){
            return;
        }

        foreach($servers as $id){
            $serverData = self::serverInfo($id);
            if(!is_array($serverData) || !isset($serverData['run']) || !is_array($serverData['run']) || array_key_exists('exactJavaVersion', $serverData['run'])){
                continue;
            }
            if(!isset($serverData['version']['type'], $serverData['version']['version'], $serverData['version']['specialVersion'])){
                continue;
            }

            $serverData = self::setJavaVersions($serverData);
            if(!self::setServerInfo($id, $serverData)){
                mklog(2, "Failed to save the Java version for server " . $id);
                continue;
            }

            $exact = $serverData['run']['exactJavaVersion'];
            $min = $serverData['run']['minJavaVersion'];
            mklog(1, "Server " . $id . " will run on " . ($exact > 0 ? "Java " . $exact : (is_int($min) && $min > 0 ? "Java " . $min . " or newer" : "the java on PATH, as its Java version is unknown")));
        }
    }
    /**
     * @internal
     */
    public static function command($line):void{
        $lines = str_getcsv($line, ' ', '"', "\\");
        if($lines[0] === "server"){
            if(isset($lines[1])){
                $servers = [];
                if($lines[1] === "all"){
                    $servers = self::allServers();
                    if(!is_array($servers)){
                        echo "Failed to get servers list\n";
                        return;
                    }
                }
                elseif($lines[1] === "main"){
                    $servers = settings::read('mainServers');
                    if(!is_array($servers)){
                        echo "Failed to get main servers list\n";
                        return;
                    }
                }
                elseif($lines[1] === "on" || $lines[1] === "off"){
                    $wantedState = $lines[1] === "on" ? "online" : "stopped";

                    $states = self::getManagerServerStates(false);
                    if(!is_array($states)){
                        echo "Failed to get server states\n";
                        return;
                    }

                    foreach($states as $server => $status){
                        if($status['state'] === $wantedState){
                            $servers[] = $server;
                        }
                    }
                    unset($server);
                }
                elseif(self::validateId($lines[1], false)){
                    $servers[] = $lines[1];
                }
                else{
                    echo "Unknown server group or id\n";
                    return;
                }
    
                if(empty($servers)){
                    echo "There are no servers that match the current criteria\n";
                    return;
                }
    
                if(isset($lines[2])){
                    if($lines[2] === "list"){
                        if(empty($servers)){
                            echo "There are no servers to list\n";
                            return;
                        }

                        $states = [];
                        $showRunning = false;
                        
                        if($lines[1] === "off" || $lines[1] === "on"){
                            foreach($servers as $server){
                                $states[$server] = ($lines[1] === "on" ? "online" : "stopped");
                            }
                            $showRunning = true;
                        }

                        if(!$showRunning && isset($lines[3]) && $lines[3] === "ping"){
                            echo "Getting server states...\n";
                            $states = self::getManagerServerStates(false);
                            if(!is_array($states)){
                                $states = [];
                            }
                            foreach($states as $server => $status){
                                $states[$server] = $status['state'];
                            }
                            $showRunning = true;
                        }

                        $columnNames = $showRunning ? ["Server ID"=>9, "Type"=>11, "Version"=>9, "State"=>7, "Name"=>26] : ["Server ID"=>9, "Type"=>11, "Version"=>10, "Name"=>30];
                        $rowsData = [];
                        foreach($servers as $server){
                            if(!self::validateId($server, true)){
                                continue;
                            }

                            $serverData = self::serverInfo($server);
                            if(!is_array($serverData)){
                                $serverData = [];
                            }

                            $lineItem = [];
                            $lineItem[] = $server;
                            $lineItem[] = isset($serverData['version']['type']) ? $serverData['version']['type'] : "Unknown";
                            $lineItem[] = isset($serverData['version']['version']) ? $serverData['version']['version'] : "Unknown";
                            if($showRunning){
                                $lineItem[] = isset($states[$server]) ? $states[$server] : "Unknown";
                            }
                            $lineItem[] = isset($serverData['name']) ? $serverData['name'] : "Unknown";

                            $rowsData[] = $lineItem;
                        }

                        echo commandline_list::table($columnNames, $rowsData);
                        return;
                    }
                }
    
                foreach($servers as $server){
                    if(isset($lines[2])){
                        if($lines[2] === "stop"){
                            if(!self::stop($server)){
                                echo "Failed to stop server\n";
                            }
                        }
                        elseif($lines[2] === "start"){
                            if(!self::start($server)){
                               echo "Failed to start server\n";
                            }
                        }
                        elseif($lines[2] === "backup"){
                            $backupName = "";
                            if(isset($lines[3])){
                                $lines[3] = strtolower($lines[3]);
                                if(preg_match("/^[a-z0-9]+$/", $lines[3]) === 1){
                                    $backupName = $lines[3];
                                }
                            }

                            $overwrite = (isset($lines[4]) && $lines[4] === "yes");
                            
                            if(!self::backupServer($server, $backupName, $overwrite)){
                                echo "Failed to backup server\n";
                            }
                        }
                        elseif($lines[2] === "sendcommand"){
                            if(isset($lines[3])){
                                array_shift($lines);
                                array_shift($lines);
                                array_shift($lines);
                                $command = implode(" ",$lines);
                                if(!self::sendCommand($server,$command)){
                                    echo "Failed to send command to server\n";
                                }
                            }
                        }
                        else{
                            echo "Unknown action\n";
                        }
                    }
                    else{
                        echo "No action specified\n";
                    }
                }
            }
            else{
                echo "Server or group not specified\n";
            }
        }
        elseif($lines[0] === "create"){
            array_shift($lines);

            $version = [];
            $serverData = [];

            foreach($lines as $line){
                $name = substr($line, 0, strpos($line, "="));
                $value = substr($line, strpos($line, "=") +1);

                if($name === "type"){
                    $version['type'] = $value;
                }
                elseif($name === "chan"){
                    $version['channel'] = $value;
                }
                elseif($name === "ver"){
                    $version['version'] = $value;
                }
                elseif($name === "sver"){
                    if(is_numeric($value) && strpos($value, ".") === false){
                        $value = intval($value);
                    }
                    $version['specialVersion'] = $value;
                }
                elseif($name === "name"){
                    $serverData['name'] = $value;
                }
                else{
                    echo "Unknown value name: " . $name . "\n";
                }
            }
            
            $server = self::createServer($version, $serverData);

            if(is_string($server)){
                echo "Created server " . $server . "\n";
            }
            else{
                echo "Failed to create server\n";
            }
        }
        else{
            echo "Command not found!\n";
        }
    }
    //Server information
    private static function readServerTypeInfo():array|false{
        $defaults = json::readFile('packages/mcservers/files/typeInfo.json');
        if(!is_array($defaults)){
            mklog(2, 'Failed to read server type information defaults');
            return false;
        }
        
        if(!isset($defaults['default']) || !is_array($defaults['default'])){
            mklog(2, 'Failed to read default server type information');
            return false;
        }
        if(!isset($defaults['getLatest']) || !is_array($defaults['getLatest'])){
            mklog(2, 'There is no type specific information on where to get the latest versions');
            return false;
        }

        if(!isset($defaults['types']) || !is_array($defaults['types'])){
            mklog(1, 'There is no type specific default server information, this is not normal');
            $defaults['types'] = [];
        }

        return $defaults;
    }
    /**
     * Lists the known server types in the typeInfo.json file.
     *
     * @return array|false A list of server types on success or false on failure.
     */
    public static function listKnownServerTypes():array|false{
        $defaults = self::readServerTypeInfo();
        if($defaults === false){return false;}
        $knownTypes = [];

        foreach($defaults['types'] as $type => $typeInfo){
            if(!is_string($type) || !is_array($typeInfo)){
                continue;
            }
            $typeNames = explode("+", $type);
            foreach($typeNames as $typeName){
                $typeArgs = explode(":", $typeName);
                if(!in_array($typeArgs[0], $knownTypes)){
                    $knownTypes[] = $typeArgs[0];
                }
            }
        }

        sort($knownTypes);

        return $knownTypes;
    }
    /**
     * Gets the default server information for a given minecraft server type and version.
     *
     * @param string $requestedType The type ofminecraft server.
     * @param string $requestedVersion The version of minecraft.
     * @param string|integer $requestedSpecialVersion The type specific sub version.
     * @param boolean $checkType Default of true. Is weather to check if the server type actually exists in the typeInfo.json file.
     * @return array|false Returns the default server information for a specific type and version on success or false on failure.
     */
    public static function serverTypeInfo(string $requestedType, string $requestedVersion, string|int $requestedSpecialVersion, $checkType=true):array|false{
        $defaults = self::readServerTypeInfo();
        if($defaults === false){return false;}

        $info = $defaults['default'];
        $validType = false;

        foreach($defaults['types'] as $type => $typeInfo){
            if(!is_string($type) || !is_array($typeInfo)){
                continue;
            }

            $typeNames = explode("+", $type);
            foreach($typeNames as $typeName){

                $typeArgs = explode(":", $typeName);

                if($typeArgs[0] !== $requestedType){
                    continue;
                }

                if(isset($typeArgs[1])){
                    if(self::compareMinecraftVersions($typeArgs[1], $requestedVersion) === 1){
                        continue;
                    }
                }

                if(isset($typeArgs[2])){
                    if(self::compareMinecraftVersions($typeArgs[2], $requestedSpecialVersion) === 1){
                        continue;
                    }
                }

                $info = self::arrayMergeRecursive($info, $typeInfo);
                $validType = true;
            }
        }

        if($checkType && !$validType){
            return false;
        }

        $info['version']['type'] = $requestedType;
        $info['version']['version'] = $requestedVersion;
        $info['version']['specialVersion'] = $requestedSpecialVersion;

        return $info;
    }
    /**
     * Gets the information on how to find the latest version information for a given server type.
     *
     * @param string $requestedType The type of minecraft server.
     * @return array|false Information on how to get the latest version information for the server type.
     */
    public static function serverTypeGetLatestInfo(string $requestedType):array|false{
        $typeInfo = self::readServerTypeInfo();
        if(!is_array($typeInfo)){
            return false;
        }

        foreach($typeInfo['getLatest'] as $types => $functions){
            $types = explode("+", $types);

            if(in_array($requestedType, $types)){
                if(!is_array($functions) || !isset($functions['version']) || !is_string($functions['version'])){
                    return false;
                }

                return $functions;
            }
        }

        return false;
    }
    /**
     * Tests weather a given server id is valid.
     *
     * @param string $id The id to be tested.
     * @param boolean $dontTestFile Skips checking if the server actually exists.
     * @return boolean Weather the id is valid.
     */
    public static function validateId(string $id, bool $dontTestFile):bool{
        if(strlen($id) === 3 && preg_match("/^[0-9]+$/",$id)){
            if($dontTestFile){
                return true;
            }
            else{
                $serversPath = self::serverDir();
                if(is_string($serversPath)){
                    return is_file(self::joinPath($serversPath, $id, "mcserversInfo.json"));
                }
            }
        }

        return false;
    }
    /**
     * Finds out if a specific server has RCON enabled or not.
     *
     * @param string $id The id of the server.
     * @return boolean True if the server has RCON enabled, false otherwise.
     */
    public static function serverHasRcon(string $id):bool{
        $serverInfo = self::serverInfo($id);
        if(!is_array($serverInfo)){
            return false;
        }

        if($serverInfo['spec']['hasRcon']){
            if($serverInfo['spec']['hasPropertiesFile']){
                $properties = self::parseServerPropertiesFile($id);
                if(is_array($properties)){
                    return isset($properties['enable-rcon']) && ($properties['enable-rcon'] === "true");
                }
            }
            else{
                return true;
            }
        }

        return false;
    }
    /**
     * Gets the server information for a specific server.
     *
     * @param string $id The id of the server.
     * @return mixed An array of server information on success or false on failure.
     */
    public static function serverInfo(string $id):mixed{
        $serversPath = self::serverDir($id);
        if(is_string($serversPath)){
            return json::readFile(self::joinPath($serversPath, "mcserversInfo.json"), false);
        }

        return false;
    }
    private static function setServerInfo(string $id, array $info):bool{
        $serverDir = self::serverDir($id);
        if(!is_string($serverDir)){
            return false;
        }

        return json::writeFile(self::joinPath($serverDir, "mcserversInfo.json"), $info, true);
    }
    //Server properties file
    /**
     * Gets the standard server.properties file information.
     *
     * @return array|false An array describing all parts of a properties file on success or false on failure.
     */
    public static function serverPropertiesFileInfo():array|false{
        return json::readFile('packages/mcservers/files/serverPropertiesInfo.json');
    }
    /**
     * Reads a servers server.properties file.
     *
     * @param string $id The id of the server.
     * @return array|false The parsed properties file on success or false on failure.
     */
    public static function parseServerPropertiesFile(string $id):array|false{
        if(!self::validateId($id,false)){
            return false;
        }

        $info = self::serverInfo($id);
        if(!is_array($info)){
            return false;
        }

        if($info['spec']['hasPropertiesFile'] !== true){
            return false;
        }

        $serverDir = self::serverDir(); //Should be correct as serverinfo is an array

        return self::readPropertiesFile(self::joinPath($serverDir, $id, "server.properties"));
    }
    /**
     * Writes a servers server.properties file.
     *
     * @param string $id The id of the server.
     * @param array $data The data to put in the server.properties file.
     * @return boolean True on success or false on failure.
     */
    public static function writeServerPropertiesFile(string $id, array $data):bool{
        if(!self::validateId($id,false)){
            return false;
        }

        $info = self::serverInfo($id);
        if(!is_array($info)){
            return false;
        }

        if($info['spec']['hasPropertiesFile'] !== true){
            return false;
        }

        $serversDir = self::serverDir(); //Should be correct as serverinfo is an array

        return self::writeIniFile(self::joinPath($serversDir, $id, "server.properties"), $data);
    }
    /**
     * Puts back RCON settings a server's server.properties has lost, which mcservers needs to tell when a server is online.
     * Minecraft fills in missing ones with an empty password (which turns RCON off) and port 25575 (which every server would share),
     * so those are replaced with a new password and the server's own ports, like a new server gets.
     *
     * @param string $id The id of the server.
     * @param array $serverInfo The server's information.
     * @return array The properties that were set, empty if nothing needed setting.
     */
    private static function repairRconProperties(string $id, array $serverInfo):array{
        if(($serverInfo['spec']['hasPropertiesFile'] ?? false) !== true || ($serverInfo['spec']['hasRcon'] ?? false) !== true){
            return [];
        }
        $properties = self::parseServerPropertiesFile($id);
        if(!is_array($properties) || ($properties['enable-rcon'] ?? "") !== "true"){
            return [];
        }

        $edits = [];
        if(trim((string) ($properties['rcon.password'] ?? "")) === ""){
            $edits['rcon.password'] = self::randomStuff();
        }
        $rconPort = (string) ($properties['rcon.port'] ?? "");
        if(!ctype_digit($rconPort) || $rconPort === "25575"){
            $edits['rcon.port'] = '23' . $id;
        }
        $queryPort = (string) ($properties['query.port'] ?? "");
        if(!ctype_digit($queryPort) || ($queryPort === "25565" && ($properties['server-port'] ?? "") !== "25565")){
            $edits['query.port'] = '22' . $id;
        }

        if($edits === []){
            return [];
        }
        if(!self::editServerPropertiesFile($id, $edits)){
            mklog(2, "Failed to set the RCON settings in server.properties for server " . $id);
            return [];
        }
        return array_keys($edits);
    }
    /**
     * Edits a servers server.properties file, usefull for changing single settings.
     *
     * @param string $id The id of the server.
     * @param array $edits An array of changes to the properties file.
     * @return boolean True on success or false on failure.
     */
    public static function editServerPropertiesFile(string $id, array $edits):bool{
        $existing = self::parseServerPropertiesFile($id);
        if(!is_array($existing)){
            return false;
        }

        $data = array_merge($existing, $edits);

        return self::writeServerPropertiesFile($id, $data);
    }
    //Server creation
    private static $lastCreateError = "";
    private static $createWorkers = []; // id => process making it, see queueCreate()
    /**
     * Logs why making a server failed, and keeps it for creationStatus().
     */
    private static function createFailed(string $error):bool{
        self::$lastCreateError = $error;
        mklog(2, $error);
        return false;
    }
    /**
     * Creates a minecraft server.
     *
     * @param array $version An array optionally specifying a type, version, specialVersion and channel.
     * @param array $serverData An array of overrides to the default server information such as the servers name, memory and more, see the github readme Server Data section.
     * @return string|false The id of the server on success or false on failure.
     */
    public static function createServer(array $version=[], array $serverData=[], ?string $id=null):string|false{
        self::$lastCreateError = "";
        if($id !== null && (preg_match('/^\d{3}$/', $id) !== 1 || $id === "000")){
            return self::createFailed("Invalid server id " . $id);
        }
        $version = self::makeVersionInfo($version);
        if(!is_array($version)){
            return self::createFailed("Failed to populate version information");
        }
        if(!self::validVersionInfo($version)){
            return self::createFailed("The version has characters a version can't have");
        }

        $customArgsWereSpecified = isset($serverData['run']['customArgs']) && is_string($serverData['run']['customArgs']);

        if(isset($serverData['configVersion'])){unset($serverData['configVersion']);}
        if(isset($serverData['version'])){unset($serverData['version']);}

        $defaultServerData = self::serverTypeInfo($version['type'], $version['version'], $version['specialVersion']);
        if(!is_array($defaultServerData)){
            return self::createFailed("Unknown server type " . $version['type']);
        }
        unset($version);
        $defaultServerData['name'] = (['neoforge' => "NeoForge"][$defaultServerData['version']['type']] ?? ucfirst($defaultServerData['version']['type'])) . " Server " . date("Y-m-d H:i:s");

        $serverData = self::appendData($defaultServerData, $serverData);
        unset($defaultServerData);
        
        $serversPath = self::serverDir();
        if(!is_string($serversPath)){
            return self::createFailed("The servers folder (the serversPath setting) couldn't be found or made" . (self::$lastFileError !== null ? ": " . self::$lastFileError : ""));
        }
        $server = 1;
        // The main PC chooses ids when there are nodes, so they are unique across PCs.
        if($id !== null){
            if(file_exists(self::joinPath($serversPath, $id))){
                return self::createFailed("Server " . $id . " already exists on this PC");
            }
            $server = $id;
        }
        $retired = $id === null ? array_map('strval', array_keys(self::retiredIds())) : [];
        while($id === null && $server < 999){
            $server = str_pad($server,3,"0",STR_PAD_LEFT);
            if(file_exists(self::joinPath($serversPath, $server)) || in_array($server, $retired, true)){
                $server ++;
            }
            else{
                break;
            }
        }

        if(is_int($server)){
            return self::createFailed('It is suspected that the maximum number of servers has been reached (999)');
        }

        mklog(1, 'Creating server with id ' . $server);

        $serverDir = self::joinPath($serversPath, $server);
        
        if(!files::mkFolder($serverDir)){
            return self::createFailed('Failed to create server folder');
        }
        // A server that couldn't be made is deleted, so its id can be used again.
        $abandon = function(string $error) use ($serverDir, $server):bool{
            // An installer's output is kept next to the file saying how making the server went, as the folder is deleted.
            $installerLog = self::joinPath($serverDir, "installer.log");
            $stateFile = self::creationStateFile($server);
            if(is_file($installerLog) && $stateFile !== ""){
                $kept = substr($stateFile, 0, -strlen(".json")) . "-installer.log";
                if(@rename($installerLog, $kept)){
                    $error = str_contains($error, $installerLog) ? str_replace($installerLog, $kept, $error) : $error . " (the installer's output is in " . $kept . ")";
                }
            }
            self::createFailed($error);
            $tries = 0;
            do{
                $deleted = self::deleteSome($serverDir, 10.0);
            }while($deleted === false && ++$tries < 30);
            if($deleted === true){
                @rmdir($serverDir);
            }
            if(is_dir($serverDir)){
                mklog(2, "Couldn't delete " . $serverDir . " of the server that couldn't be made, delete it so its id can be used again");
            }
            return false;
        };

        if(is_string($serverData['setup']['installerFunction'])){
            if(!self::saferEval(self::tagServerInfo($serverData['setup']['installerFunction'], $serverData['version'], $serverDir))){
                return $abandon(self::installerError($serverData['setup']['installerFunction']));
            }
            $installed = self::installedFile($serverData, $serverData['version'], $serverDir);
            if($installed !== null && !is_file($installed)){
                return $abandon("The installer finished, but " . $installed . " isn't there");
            }
        }

        if(!self::runJarPathFunction($serverData, $serverDir)){
            return $abandon("Failed to get the server's jar");
        }

        $serverData = self::setJavaVersions($serverData);

        if(!$customArgsWereSpecified){
            $serverData['run']['customArgs'] .= self::defaultArgs($serverData['version']['type'], $serverData['version']['version'], $serverData['version']['specialVersion']);
        }

        if($serverData['spec']['hasEula']){
            if(!files::mkFile(self::joinPath($serverDir, "eula.txt"), "eula=true")){
                return $abandon("Failed to write eula.txt");
            }
        }

        if(!self::setServerInfo($server, $serverData)){
            return $abandon('Failed to save server information');
        }

        if($serverData['setup']['startServerToMakeConfigFiles']){
            mklog(1, "Pre-running server " . $server . " to generate config files");

            if(!self::manage($server, "start", "prerun")){
                return self::createFailed("Failed to pre-start server " . $server);
            }

            foreach(["online", "stopped"] as $state){
                $tries = 0;
                while(self::serverStatus($server) !== $state){
                    sleep(1);
                    $tries ++;

                    if($tries > 60){
                        return self::createFailed("Failed to pre-start server " . $server . " (waiting for " . $state . ")");
                    }
                }

                if($state === "online"){
                    if(!self::stop($server)){
                        return self::createFailed("Failed to pre-start server " . $server . " (sending stop command)");
                    }
                }
            }

            $existingSettings = self::serverInfo($server);
            $existingSettings['setup']['startServerToMakeConfigFiles'] = false;
            self::setServerInfo($server, $existingSettings);
        }
        
        if($serverData['spec']['hasPropertiesFile']){
            if(!is_file(self::joinPath($serverDir, "server.properties"))){
                files::mkFile(self::joinPath($serverDir, "server.properties"), "");
            }

            $newProperties = [
                'server-port' => '21' . $server,
                'query.port' => '22' . $server,
                'rcon.port' => '23' . $server,
                'motd' => 'Server ' . $server,
                'difficulty' => 'normal',
                'view-distance' => '16',
                'enable-rcon' => 'true',
                'rcon.password' => self::randomStuff()
            ];

            if(!self::editServerPropertiesFile($server, $newProperties)){
                return $abandon("Failed to edit server.properties");
            }
        }

        foreach([
            "bind" => "0.0.0.0:21" . $server,
            "port" => (int) ("21" . $server),
            "host" => "0.0.0.0",
        ] as $setting => $value){
            if(isset($serverData['specialSettings'][$setting]) && is_array($serverData['specialSettings'][$setting])){
                if(!self::specialSetting($server, $setting, "write", $value, true, true)){
                    return self::createFailed("Failed to edit custom " . $setting . " setting");
                }
            }
        }

        return $server;
    }
    /**
     * Updates a server. Types made with an installer (Forge and NeoForge) run the new version's installer in the server's folder,
     * which can take minutes: the website does that in the background with the queueUpdate action instead, which stops the server first.
     * Run it while the server is stopped.
     *
     * @param string $id The id of the minecraft server.
     * @param array $version An array optionally specifying the version, special version or channel to use for the update.
     * @param boolean $keepArgs If the server type has a way of getting default JVM arguments, setting this to true will preserve the customArgs (it will not update them).
     * @return boolean Weather the update was successful or not.
     */
    public static function updateServer(string $id, array $version=[], bool $keepArgs=false):bool{
        $result = self::updateServerResult($id, $version, $keepArgs);
        if(!$result['success']){
            mklog(2, "Failed to update server " . $id . ": " . $result['error']);
        }
        foreach($result['warnings'] as $warning){
            mklog(2, "Server " . $id . ": " . $warning);
        }
        return $result['success'];
    }
    /**
     * Updates a server, see updateServer().
     *
     * @return array ['success' => bool, 'error' => why it failed, 'warnings' => things that went wrong after it was updated, 'version' => the version it is now].
     */
    private static function updateServerResult(string $id, array $version=[], bool $keepArgs=false):array{
        $fail = fn(string $error) => ['success' => false, 'error' => $error, 'warnings' => [], 'version' => null];

        $serverData = self::serverInfo($id);
        if(!is_array($serverData)){
            return $fail("Server " . $id . " couldn't be found");
        }
        $serverDir = self::serverDir($id);
        if(!is_string($serverDir)){
            return $fail("Server " . $id . "'s folder couldn't be found");
        }

        $oldVersion = $serverData['version'];
        $version['type'] = $oldVersion['type'];
        $newVersion = self::makeVersionInfo($version);
        if(!is_array($newVersion) || $newVersion['type'] !== $version['type']){
            return $fail("The version to update to couldn't be found");
        }
        if(!self::validVersionInfo($newVersion)){
            return $fail("The version to update to has characters a version can't have");
        }
        unset($version);

        $oldType = self::serverTypeInfo($oldVersion['type'], (string) $oldVersion['version'], $oldVersion['specialVersion'] ?? "", false);
        $newType = self::serverTypeInfo($newVersion['type'], $newVersion['version'], $newVersion['specialVersion']);
        if(!is_array($newType) || !is_array($oldType)){
            return $fail("Unknown server type " . $newVersion['type']);
        }

        // How the type is set up comes from typeInfo.json as it is now, for servers made by older versions of mcservers.
        foreach(['installerFunction', 'jarPathFunction', 'installedFile', 'versionFiles'] as $key){
            $serverData['setup'][$key] = $newType['setup'][$key] ?? false;
        }
        $serverData['version'] = $newVersion;

        if(is_string($newType['setup']['installerFunction'])){
            // The installer adds the new version next to the old one, so if it fails the server still starts as it was.
            if(!self::saferEval(self::tagServerInfo($newType['setup']['installerFunction'], $newVersion, $serverDir))){
                return $fail(self::installerError($newType['setup']['installerFunction']));
            }
            $installed = self::installedFile($newType, $newVersion, $serverDir);
            if($installed !== null && !is_file($installed)){
                return $fail("The installer finished, but " . $installed . " isn't there");
            }
        }
        if(!self::runJarPathFunction($serverData, $serverDir)){
            return $fail("The new version's jar couldn't be downloaded or copied to the server");
        }

        // Some versions of a type start differently, e.g. Forge from 1.20.3 starts from a shim jar instead of an arguments file.
        $oldRun = $oldType['run'];
        $newRun = $newType['run'];
        if($serverData['run']['jarFile'] === $oldRun['jarFile'] && $oldRun['jarFile'] !== $newRun['jarFile']){
            $serverData['run']['jarFile'] = $newRun['jarFile'];
        }
        if(is_string($oldRun['customArgs']) && is_string($newRun['customArgs']) && $oldRun['customArgs'] !== $newRun['customArgs']){
            $customArgs = (string) $serverData['run']['customArgs'];
            if($oldRun['customArgs'] !== "" && str_contains($customArgs, $oldRun['customArgs'])){
                $customArgs = str_replace($oldRun['customArgs'], $newRun['customArgs'], $customArgs);
            }
            elseif($oldRun['customArgs'] === "" && !str_contains($customArgs, $newRun['customArgs'])){
                $customArgs = $newRun['customArgs'] . " " . $customArgs;
            }
            $serverData['run']['customArgs'] = trim(preg_replace('/ {2,}/', ' ', $customArgs));
        }

        if(!$keepArgs){
            // Added once, updating again doesn't repeat them.
            $defaultArgs = trim(self::defaultArgs($serverData['version']['type'], $serverData['version']['version'], $serverData['version']['specialVersion']));
            if($defaultArgs !== "" && !str_contains($serverData['run']['customArgs'], $defaultArgs)){
                $serverData['run']['customArgs'] = trim($serverData['run']['customArgs'] . " " . $defaultArgs);
            }
        }

        $serverData = self::setJavaVersions($serverData);

        if(!self::setServerInfo($id, $serverData)){
            return $fail("The server's settings couldn't be saved");
        }

        // The old version's own files, which nothing uses now. The pre-update backup has them.
        $warnings = [];
        if(is_string($newType['setup']['installerFunction'])){
            $newFiles = self::versionFiles($newType, $newVersion, $serverDir);
            foreach(self::versionFiles($oldType, $oldVersion, $serverDir) as $key => $old){
                if(($newFiles[$key] ?? null) === $old || !file_exists($old)){
                    continue;
                }
                if(is_dir($old)){
                    $tries = 0;
                    do{
                        $deleted = self::deleteSome($old, 10.0);
                    }while($deleted === false && ++$tries < 30);
                }
                else{
                    $deleted = @unlink($old);
                }
                if($deleted !== true){
                    $warnings[] = "The old version's " . $old . " couldn't be deleted, it isn't needed now";
                }
            }
        }

        return ['success' => true, 'error' => "", 'warnings' => $warnings, 'version' => $newVersion];
    }
    /**
     * Why a type's installer failed: its package's lastError() (forge_installer 1.6.0, neoforge_installer), if it has one.
     *
     * @param string $installerFunction The type's installerFunction, e.g. "forge_installer::installForge(...);".
     */
    private static function installerError(string $installerFunction):string{
        if(preg_match('/^\s*([A-Za-z_][A-Za-z0-9_]*)::/', $installerFunction, $match) === 1 && class_exists($match[1], false) && method_exists($match[1], 'lastError')){
            $error = $match[1]::lastError();
            if(is_string($error) && $error !== ""){
                return $error;
            }
        }
        return "The installer failed, see installer.log in the server's folder";
    }
    /**
     * Whether a version's type, version and special version can safely be put in file names and the type's functions.
     */
    private static function validVersionInfo(array $version):bool{
        foreach(['type', 'version', 'specialVersion'] as $key){
            $value = $version[$key] ?? null;
            if(is_int($value)){
                continue;
            }
            if(!is_string($value) || ($value !== "" && preg_match('/^[A-Za-z0-9][A-Za-z0-9._+-]{0,99}$/', $value) !== 1)){
                return false;
            }
        }
        return $version['type'] !== "" && $version['version'] !== "";
    }
    /**
     * The file a server made with an installer starts from once a version is installed, see installedFile in typeInfo.json.
     *
     * @return string|null The full path, or null if the type doesn't say.
     */
    private static function installedFile(array $typeInfo, array $version, string $serverDir):?string{
        $file = $typeInfo['setup']['installedFile'] ?? false;
        if(!is_string($file) || $file === ""){
            return null;
        }
        return self::joinPath($serverDir, self::tagServerInfo($file, $version, $serverDir));
    }
    /**
     * Files and folders in a server's folder that belong to one version of its type, see versionFiles in typeInfo.json.
     *
     * @return array name => full path, only those inside the server's folder.
     */
    private static function versionFiles(array $typeInfo, array $version, string $serverDir):array{
        $files = [];
        foreach(is_array($typeInfo['setup']['versionFiles'] ?? null) ? $typeInfo['setup']['versionFiles'] : [] as $key => $file){
            if(!is_string($file) || $file === ""){
                continue;
            }
            $file = self::tagServerInfo($file, $version, $serverDir);
            // Only inside the server's folder: not starting at a root or drive, and no . or .. parts.
            if(preg_match('#(^|[\\\\/])\.\.?([\\\\/]|$)#', $file) === 1 || preg_match('#^([\\\\/]|[A-Za-z]:)#', $file) === 1){
                continue;
            }
            $files[(string) $key] = self::joinPath($serverDir, $file);
        }
        return $files;
    }
    private static function runJarPathFunction(array &$serverData, string $serverDir):bool{
        if(is_string($serverData['setup']['jarPathFunction'])){
            $jarPath = self::saferEval(self::tagServerInfo($serverData['setup']['jarPathFunction'], $serverData['version'], $serverDir));
            if(!is_string($jarPath)){
                mklog(2, "Failed to run jarPathFunction");
                return false;
            }

            $jarName = basename($jarPath);

            // The same jar is already there when updating to the version the server already has.
            $destination = self::joinPath($serverDir, $jarName);
            if(!is_file($destination) && !files::copyFile($jarPath, $destination)){
                mklog(2, "Failed to copy jar file");
                return false;
            }

            if($serverData['run']['jarFile'] !== false){
                $serverData['run']['jarFile'] = $jarName;
            }
        }

        return true;
    }
    /**
     * Works out which Java a server runs on from its type and version, and installs it if it isn't installed.
     * If the version can't be looked up, for example while offline, what the server already had is kept.
     */
    private static function setJavaVersions(array $serverData):array{
        $run = &$serverData['run'];
        $type = $serverData['version']['type'];
        $version = (string) $serverData['version']['version'];
        $specialVersion = $serverData['version']['specialVersion'];

        $exact = self::exactJavaVersion($type, $version, $specialVersion);
        if(is_int($exact)){
            $run['exactJavaVersion'] = $exact;
        }
        else{
            mklog(2, "Failed to find which Java " . $type . " " . $version . " runs on, keeping the server's current Java setting");
            $run['exactJavaVersion'] = is_int($run['exactJavaVersion'] ?? null) ? $run['exactJavaVersion'] : 0;
        }

        if($run['exactJavaVersion'] > 0){
            $run['minJavaVersion'] = $run['exactJavaVersion'];
        }
        else{
            $minJavaVersion = self::minJavaVersion($type, $version, $specialVersion);
            if(is_int($minJavaVersion)){
                $run['minJavaVersion'] = $minJavaVersion;
            }
            elseif(!is_int($run['minJavaVersion'] ?? null)){
                $run['minJavaVersion'] = false;
            }
        }
        unset($run);

        // Install the Java the server needs now, rather than finding out when it is started.
        if(self::javaExecutable($serverData, true) === null){
            mklog(2, "The Java needed by " . $type . " " . $version . " is not installed" . self::javaNeededText($serverData));
        }

        return $serverData;
    }
    /**
     * Whether Java can be installed without anyone being asked anything: always on Windows, where e_java installs it for the current user
     * without admin, and on Linux only when running as root or when sudo doesn't need a password.
     */
    private static function canInstallJavaUnattended():bool{
        if(PHP_OS_FAMILY === 'Windows' || is_admin::check()){
            return true;
        }
        if(cmd::which('sudo') === null){
            return false;
        }
        // -n fails straight away instead of asking for a password.
        exec('sudo -n true 2>/dev/null', $output, $code);
        return $code === 0;
    }
    /**
     * The Java version that would be installed for a server, for telling people what to install themselves.
     */
    private static function javaToInstall(array $serverInfo):int{
        $exact = $serverInfo['run']['exactJavaVersion'] ?? 0;
        if(is_int($exact) && $exact > 0){
            return $exact;
        }
        $min = $serverInfo['run']['minJavaVersion'] ?? 0;
        return (is_int($min) && $min > 0) ? self::ltsJavaVersion($min) : e_java::LATEST_LTS;
    }
    /**
     * Describes the Java a server needs, e.g. ", it needs Java 21", or "" when that is unknown.
     */
    private static function javaNeededText(array $serverInfo):string{
        $exact = $serverInfo['run']['exactJavaVersion'] ?? 0;
        $min = $serverInfo['run']['minJavaVersion'] ?? 0;
        if(is_int($exact) && $exact > 0){
            return ", it needs Java " . $exact;
        }
        if(is_int($min) && $min > 0){
            return ", it needs Java " . $min . " or newer";
        }
        return "";
    }
    /**
     * Finds the java executable a server runs with.
     * A server with an exactJavaVersion only runs on that version. Otherwise Forge uses forge_installer's rules (old Forge versions only run on Java 8),
     * and other types use the oldest installed Java that is at least the server's minJavaVersion, or the java on PATH when the minimum is unknown.
     *
     * @param array $serverInfo The server information.
     * @param boolean $autoInstall Install a suitable Java when none is installed.
     * @return string|null The java executable, or null if a suitable Java is not installed.
     */
    private static function javaExecutable(array $serverInfo, bool $autoInstall=false):?string{
        $type = $serverInfo['version']['type'] ?? '';
        $version = (string) ($serverInfo['version']['version'] ?? '');

        $exact = $serverInfo['run']['exactJavaVersion'] ?? 0;
        if(is_int($exact) && $exact > 0){
            $java = e_java::path($exact);
            if($java === null && $autoInstall){
                mklog(1, ucfirst($type) . " $version runs on Java $exact, installing it");
                if(e_java::install($exact)){
                    $java = e_java::path($exact);
                }
            }
            return $java;
        }

        if($type === "forge"){
            return forge_installer::javaExecutable($version, $autoInstall);
        }

        $minimum = $serverInfo['run']['minJavaVersion'] ?? 0;
        if(!is_int($minimum) || $minimum < 1){
            $java = e_java::path();
            if($java === null && $autoInstall && e_java::install()){
                $java = e_java::path();
            }
            return $java;
        }

        $java = e_java::path($minimum, true);
        if($java === null && $autoInstall){
            // The first long term support version that is new enough, e.g. 21 when 18 is the minimum.
            $install = self::ltsJavaVersion($minimum);
            mklog(1, ucfirst($type) . " $version needs Java $minimum or newer, installing Java $install");
            if(e_java::install($install)){
                $java = e_java::path($minimum, true);
            }
        }
        return $java;
    }
    /**
     * Fills out the version information using the Getlatest data, see readme.
     *
     * @param array $version An array optionally specifying a type, channel, version or special version.
     * @return array|null The full version array with type, version and special version set correctly or null on failure.
     */
    public static function makeVersionInfo(array $version):?array{
        if(isset($version['type']) && is_string($version['type']) && isset($version['version']) && is_string($version['version']) && isset($version['specialVersion']) && in_array(gettype($version['specialVersion']), ["string", "integer"])){
            return $version;
        }
        
        if(!isset($version['type']) || !is_string($version['type'])){
            $version['type'] = "vanilla";
        }

        $getLatest = self::serverTypeGetLatestInfo($version['type']);
        if(!is_array($getLatest)){
            mklog(2, "Failed to get info on how to get the latest version of server type " . $version['type']);
            return null;
        }
        
        if(!isset($version['channel'])){
            $version['channel'] = null;
        }

        $version['channel'] = self::doChannelSelection($getLatest, $version['channel']);

        if(!isset($version['version']) || !is_string($version['version'])){
            if(!isset($getLatest['version']) || !is_string($getLatest['version'])){
                mklog(2, "There is no information on how to get the latest version for server type " . $version['type']);
                return null;
            }

            $result = self::saferEval(self::tagServerInfo($getLatest['version'], $version, ""));
            if(!is_string($result)){
                mklog(2, "Failed to run getLatest version function");
                return null;
            }
            $version['version'] = $result;
        }

        if(!isset($getLatest['specialVersionSuccessType']) || !is_string($getLatest['specialVersionSuccessType'])){
            $getLatest['specialVersionSuccessType'] = "string";
        }

        if(!isset($version['specialVersion']) || gettype($version['specialVersion']) !== $getLatest['specialVersionSuccessType']){
            if(isset($getLatest['specialVersion']) && is_string($getLatest['specialVersion'])){
                $result = self::saferEval(self::tagServerInfo($getLatest['specialVersion'], $version, ""));
                if(gettype($result) !== $getLatest['specialVersionSuccessType']){
                    // Most often a version with no builds on the channel (a new Minecraft version's builds are alpha or beta at first).
                    $builds = is_string($getLatest['listSpecialVersions'] ?? null) ? self::saferEval(self::tagServerInfo($getLatest['listSpecialVersions'], $version, "")) : null;
                    if($builds === []){
                        // The channels after this one in the type's list are the less stable ones.
                        $channels = is_array($getLatest['channels'] ?? null) ? $getLatest['channels'] : [];
                        $position = array_search($version['channel'] ?? null, $channels, true);
                        $lessStable = $position === false ? [] : array_slice($channels, $position + 1);
                        mklog(2, "There are no " . ($version['channel'] ?? "") . " builds of " . ($version['type'] ?? "") . " " . ($version['version'] ?? "")
                            . ($lessStable !== [] ? " yet, a less stable channel may have some (" . implode(" or ", array_map(fn($c) => "chan=" . $c, $lessStable)) . ")" : ""));
                    }
                    else{
                        mklog(2, "Failed to run getLatest specialVersion function");
                    }
                    return null;
                }
                $version['specialVersion'] = $result;
            }
        }

        if(!isset($version['specialVersion'])){
            if($getLatest['specialVersionSuccessType'] === "integer"){
                $version['specialVersion'] = 0;
            }
            else{
                $version['specialVersion'] = "";
            }
        }

        return $version;
    }
    private static function doChannelSelection(array $getLatest, ?string $wantedChannel=null):string{
        if(is_string($wantedChannel)){
            if(!isset($getLatest['channels']) || !is_array($getLatest['channels'])){
                mklog(2, "The current server type has no channels");
                return "";
            }
            if(in_array($wantedChannel, $getLatest['channels'])){
                return $wantedChannel;
            }
            else{
                mklog(2, "Invalid server type channel " . $wantedChannel . ", setting to default");
            }
        }
        
        if(isset($getLatest['channels']) && is_array($getLatest['channels']) && isset($getLatest['channels'][0]) && is_string($getLatest['channels'][0])){
            return $getLatest['channels'][0];
        }
        
        return "";
    }
    /**
     * Gets the major version of the currently installed java version.
     *
     * @return integer The major java version that is installed or 0 on failure.
     */
    public static function whatJavaVersionIsInstalled():int{
        // The java on PATH, servers themselves run with the Java they need, see javaExecutable().
        return e_java::version();
    }
    /**
     * Lists the available update channels for a specific server type.
     *
     * @param string $type The type of minecraft server.
     * @return array|null The list of channels on success or null on failure.
     */
    /**
     * The special version (build) a type recommends for a Minecraft version, such as Forge's recommended builds, from the type's
     * recommendedSpecialVersion in typeInfo.json's getLatest.
     *
     * @return string|integer|null The build, or null if the type doesn't say or there is none for that version.
     */
    public static function recommendedSpecialVersion(string $type, string $version):string|int|null{
        $getLatest = self::serverTypeGetLatestInfo($type);
        if(!is_array($getLatest) || !is_string($getLatest['recommendedSpecialVersion'] ?? null) || trim($version) === ""){
            return null;
        }
        $result = self::saferEval(self::tagServerInfo($getLatest['recommendedSpecialVersion'], ['type' => $type, 'version' => $version], ""));
        return is_string($result) || is_int($result) ? $result : null;
    }
    /**
     * The versions of a PaperMC project (e.g. velocity) that have builds in a channel or a more stable one, newest first.
     * Velocity's releases are its recommended builds, and its snapshots have none.
     */
    /**
     * The newest version of a PaperMC project (paper, waterfall...) that has a build on a channel (or a more stable one), as a new
     * Minecraft version only has alpha or beta builds for its first weeks. Stops at the first one, unlike papermcVersionsWithBuilds().
     *
     * @return string|null The version, or null if none has one or the API can't be reached.
     */
    public static function papermcLatestVersionWithBuilds(string $project, string $channel):?string{
        $versions = papermc_downloads_api_v3::listVersions($project);
        if(!is_array($versions)){
            return null;
        }
        foreach($versions as $version){
            $builds = papermc_downloads_api_v3::listBuilds($project, (string) $version, $channel);
            if(is_array($builds) && $builds !== []){
                return (string) $version;
            }
        }
        return null;
    }
    public static function papermcVersionsWithBuilds(string $project, string $channel):?array{
        $versions = papermc_downloads_api_v3::listVersions($project);
        if(!is_array($versions)){
            return null;
        }
        $with = [];
        foreach($versions as $version){
            $builds = papermc_downloads_api_v3::listBuilds($project, (string) $version, $channel);
            if(is_array($builds) && $builds !== []){
                $with[] = $version;
            }
        }
        return $with;
    }
    public static function listChannels(string $type):?array{
        $getLatest = self::serverTypeGetLatestInfo($type);
        if(!is_array($getLatest)){
            mklog(2, "Failed to get channels info for type " . $type);
            return null;
        }

        if(!isset($getLatest['channels']) || !is_array($getLatest['channels']) || !array_is_list($getLatest['channels'])){
            return [];
        }

        return $getLatest['channels'];
    }
    /**
     * Lists the available versions for a specific server type, optionally using a specific update channel and after a specific version.
     *
     * @param string $type The type of minecraft server.
     * @param string|null $channel The update channel to use.
     * @param string|null $after Specifies weather to show all versions after a specific version.
     * @param bool $includeAfter Whether to include the $after version itself too, such as for updating to a newer build of the same version.
     * @return array|null The list of versions matching the criteria on success or false on failure.
     */
    public static function listVersions(string $type, ?string $channel=null, ?string $after=null, bool $includeAfter=false):?array{
        $getLatest = self::serverTypeGetLatestInfo($type);
        if(!is_array($getLatest)){
            mklog(2, "Failed to get info on how to get the latest version of server type " . $type);
            return null;
        }

        $channel = self::doChannelSelection($getLatest, $channel);

        if(!isset($getLatest['listVersions']) || !is_string($getLatest['listVersions'])){
            mklog(2, "The server type " . $type . " has no listVersions function");
            return null;
        }

        $versions = self::saferEval(self::tagServerInfo($getLatest['listVersions'], ['type'=>$type,'channel'=>$channel], ""));
        if(!is_array($versions)){
            mklog(2, "Failed to run listVersions function");
            return null;
        }

        if(is_string($after) && $after !== ""){
            foreach($versions as $key => $version){
                $comparison = self::compareServerVersions($type, (string) $version, $after);
                if($comparison !== 1 && !($includeAfter && $comparison === 0)){
                    unset($versions[$key]);
                }
            }
            $versions = array_values($versions);
        }

        return $versions;
    }
    /**
     * Lists the special versions for a specific server type and version.
     *
     * @param string $type The type of the minecraft server.
     * @param string $version The minecraft version of the minecraft server.
     * @param string|null $channel The update channel to use.
     * @return array|null A list of available special versions on success or null on failure.
     */
    public static function listSpecialVersions(string $type, string $version, ?string $channel=null):?array{
        if(trim($version) === ""){
            return [];
        }
        $getLatest = self::serverTypeGetLatestInfo($type);
        if(!is_array($getLatest)){
            mklog(2, "Failed to get info on how to get the latest version of server type " . $type);
            return null;
        }

        $channel = self::doChannelSelection($getLatest, $channel);

        if(!isset($getLatest['listSpecialVersions']) || !is_string($getLatest['listSpecialVersions'])){
            mklog(2, "The server type " . $type . " has no listSpecialVersions function");
            return null;
        }

        $specialVersions = self::saferEval(self::tagServerInfo($getLatest['listSpecialVersions'], ['type'=>$type,'version'=>$version,'channel'=>$channel], ""));
        if(!is_array($specialVersions)){
            mklog(2, "Failed to run listSpecialVersions function");
            return null;
        }

        return $specialVersions;
    }
    /**
     * Gets the minimum required major java version required to run a minecraft server of a specific type, version and special version.
     *
     * @param string $type The type of minecraft server.
     * @param string $version The minecraft version of the server.
     * @param string|integer $specialVersion The special version of the server.
     * @return integer|null An integer on success or null on failure, 0 means that type or version does not have a minimum required java version.
     */
    public static function minJavaVersion(string $type, string $version, string|int $specialVersion):?int{
        $getLatest = self::serverTypeGetLatestInfo($type);
        if(!is_array($getLatest)){
            mklog(2, "Failed to get info for minimum java version to run server " . $type . "/" . $version);
            return null;
        }

        if(!isset($getLatest['minimumJavaVersion']) || !is_string($getLatest['minimumJavaVersion'])){
            mklog(1, "The selected type does not say what java version is required to run it");
            return 0;
        }

        $requiredVersion = self::saferEval(self::tagServerInfo($getLatest['minimumJavaVersion'], ['type'=>$type,'version'=>$version,'specialVersion'=>$specialVersion], ""));
        if(!is_numeric($requiredVersion)){
            mklog(2, "Failed to run minimumJavaVersion function for server type " . $type);
            return null;
        }

        return intval($requiredVersion);
    }
    /**
     * Gets the Java version a server of a specific type, version and special version should run on, it runs on exactly that version.
     * Uses the type's exactJavaVersion in typeInfo.json. Types with no Java rule there, such as servers added by hand,
     * use the Java their Minecraft version is made for, see minecraftJavaVersion().
     *
     * @param string $type The type of minecraft server.
     * @param string $version The minecraft version of the server.
     * @param string|integer $specialVersion The special version of the server.
     * @return integer|null The major Java version, 0 when the type only has a minimum (see minJavaVersion()) or it is unknown, or null on failure.
     */
    public static function exactJavaVersion(string $type, string $version, string|int $specialVersion):?int{
        $getLatest = self::serverTypeGetLatestInfo($type);

        if(is_array($getLatest) && isset($getLatest['exactJavaVersion']) && is_string($getLatest['exactJavaVersion'])){
            $javaVersion = self::saferEval(self::tagServerInfo($getLatest['exactJavaVersion'], ['type'=>$type,'version'=>$version,'specialVersion'=>$specialVersion], ""));
            if(!is_numeric($javaVersion)){
                mklog(2, "Failed to run exactJavaVersion function for server type " . $type);
                return null;
            }
            return intval($javaVersion);
        }

        if(is_array($getLatest) && isset($getLatest['minimumJavaVersion'])){
            return 0;
        }

        return self::minecraftJavaVersion($version) ?? 0;
    }
    /**
     * Gets the Java a Minecraft version's server is made for: the version Mojang runs it with, as a long term support version
     * (Minecraft 1.17 was made for Java 16, which can no longer be installed, so it is 17).
     *
     * @param string $minecraftVersion The Minecraft version, e.g. 1.12.2, 1.21.1, 26.1 or a snapshot.
     * @return integer|null The major Java version, or null if it isn't a Minecraft version.
     */
    public static function minecraftJavaVersion(string $minecraftVersion):?int{
        // forge_installer's rules cover every release without downloading anything.
        $java = forge_installer::minimumJavaVersion($minecraftVersion);

        if($java === null){
            // Snapshots and pre-releases: Mojang's details for the version say which Java it uses.
            $mojang = minecraft_releases_api::minimumJavaVersion($minecraftVersion, true);
            $java = is_int($mojang) ? $mojang : null;
        }

        return $java === null ? null : self::ltsJavaVersion($java);
    }
    /**
     * The first long term support Java version that is at least a version, e.g. 17 for 16, or the version itself if it is newer than all of them.
     */
    private static function ltsJavaVersion(int $major):int{
        foreach([8, 11, 17, 21, 25] as $lts){
            if($lts >= $major){
                return $lts;
            }
        }
        return $major;
    }
    /**
     * Gets the default extra JVM arguments for a specific server type, version and special version.
     *
     * @param string $type The type of the server.
     * @param string $version The minecraft version of the server.
     * @param string|integer $specialVersion The special version of the server.
     * @return string The default extra JVM arguments or an empty string if there are no default arguments.
     */
    public static function defaultArgs(string $type, string $version, string|int $specialVersion):string{
        $getLatest = self::serverTypeGetLatestInfo($type);
        if(!is_array($getLatest)){
            mklog(2, "Failed to get info for recommended arguments for server " . $type . "/" . $version);
            return "";
        }

        if(!isset($getLatest['customArgs']) || !is_string($getLatest['customArgs'])){
            return "";
        }

        $customArgs = self::saferEval(self::tagServerInfo($getLatest['customArgs'], ['type'=>$type,'version'=>$version,'specialVersion'=>$specialVersion], ""));
        if(!is_string($customArgs)){
            mklog(2, "Failed to run customArgs function for server type " . $type);
            return "";
        }

        return $customArgs;
    }
    //Data processing
    /**
     * Replaces things like <words> with variable values, see string replacements in the readme.
     *
     * @param string $string The string that will be modified.
     * @param array $version An array containing info for the type, version, special version and channel.
     * @param string $serverdir The value for the <serverdir> replacement, usually a specific server folder.
     * @return string The modified string.
     */
    public static function tagServerInfo(string $string, array $version, string $serverdir):string{

        while(true){

            $innermost = self::tagServerInfo_innermost($string);
            if(!is_array($innermost)){
                break;
            }

            $start = $innermost['start'];
            $end = $innermost['end'];

            $tagParts = explode(":", substr($string, $start +1, $end - $start -1));

            //escapeing : with \
            $tag = [];
            $lastParts = "";
            foreach($tagParts as $part){
                if(substr($part, -1) === "\\"){
                    // "a\:b" is one argument "a:b"
                    $lastParts .= substr($part, 0, -1) . ":";
                }
                else{
                    $tag[] = $lastParts . $part;
                    $lastParts = "";
                }
            }
            unset($tagParts); unset($lastParts); unset($part);

            $replacement = false;

            if(in_array($tag[0], ["type", "version", "specialversion", "channel"])){
                if($tag[0] === "specialversion"){
                    $tag[0] = "specialVersion";
                }
                if(isset($version[$tag[0]])){
                    $replacement = $version[$tag[0]];
                }
            }
            elseif($tag[0] === "serverdir" || $tag[0] === "serverdiresc"){
                $replacement = $serverdir;
                if($tag[0] === "serverdiresc"){
                    // For use inside a single quoted PHP string.
                    $replacement = str_replace(["\\", "'"], ["\\\\", "\\'"], $serverdir);
                }
            }
            elseif($tag[0] === "ifwindows"){
                // <ifwindows:a:b> is a on Windows and b anywhere else, e.g. Forge's win_args.txt and unix_args.txt.
                if(count($tag) === 3){
                    $replacement = PHP_OS_FAMILY === 'Windows' ? $tag[1] : $tag[2];
                }
            }
            elseif($tag[0] === "file"){
                if(isset($tag[1]) && is_file(self::joinPath($serverdir, $tag[1]))){
                    $contents = file_get_contents(self::joinPath($serverdir, $tag[1]));
                    if(is_string($contents)){
                        $replacement = $contents;
                    }
                }
            }
            elseif($tag[0] === "yamlfile" || $tag[0] === "tomlfile"){
                if(isset($tag[1]) && is_file(self::joinPath($serverdir, $tag[1]))){
                    if($tag[0] === "yamlfile"){
                        $contents = yaml::parseFile(self::joinPath($serverdir, $tag[1]));
                    }
                    else{
                        $contents = toml::parseFile(self::joinPath($serverdir, $tag[1]));
                    }

                    if(is_array($contents) && isset($tag[2])){

                        $value = settings::doAction($contents, $tag[2], "read");

                        if(is_bool($value)){
                            $value = $value ? "true" : "false";
                        }

                        if(in_array(gettype($value), ["string","integer","double"])){
                            $replacement = (string) $value;
                        }
                    }
                }
            }

            $replacement = str_replace("\n", " ", str_replace("\r", "", $replacement));

            $string = substr($string, 0, $start) . $replacement . substr($string, $end +1);
        }

        return $string;
    }
    private static function tagServerInfo_innermost(string $text):array|null{
        $len = strlen($text);
        
        for($i = 0; $i < $len; $i++){
            if($text[$i] === '<'){
                // Found an opening <, now look for the matching >
                // Make sure there's no nested < before the >
                
                for($j = $i + 1; $j < $len; $j++){
                    if($text[$j] === '<'){
                        // Found another < before >, so this isn't innermost
                        break;
                    }
                    if($text[$j] === '>'){
                        // Found > with no < in between - this is innermost
                        return [
                            'start' => $i,
                            'end' => $j,
                        ];
                    }
                }
            }
        }
        
        return null; // No <> found
    }
    /**
     * Recirsively merge an array.
     *
     * @param array $a1 The starting array.
     * @param array $a2 The array that is put over the starting array.
     * @return array The merged array.
     */
    public static function arrayMergeRecursive(array $a1, array $a2):array{
        foreach($a2 as $key => $value){
            if(is_array($value) && isset($a1[$key]) && is_array($a1[$key])){
                $a1[$key] = self::arrayMergeRecursive($a1[$key], $value);
            }
            else{
                $a1[$key] = $value;
            }
        }

        return $a1;
    }
    private static function appendData(array $cleanArray, array $newCrapArray):array{
        foreach($cleanArray as $cleanName => $cleanValue){
            if(isset($newCrapArray[$cleanName])){
                $cleanValueDatatype = gettype($cleanValue);
                $newCrapArrayItemDatatype = gettype($newCrapArray[$cleanName]);

                if($cleanValueDatatype === "array"){
                    if($cleanName === "specialSettings"){
                        $cleanArray[$cleanName] = self::arrayMergeRecursive($cleanValue, $newCrapArray[$cleanName]);
                    }
                    else{
                        $cleanArray[$cleanName] = self::appendData($cleanValue, $newCrapArray[$cleanName]);
                    }
                }
                else{
                    if($cleanValueDatatype === $newCrapArrayItemDatatype){
                        $cleanArray[$cleanName] = $newCrapArray[$cleanName];
                    }
                }
            }
        }

        return $cleanArray;
    }
    /**
     * Generates a random string of a certain length, uses 0-9, a-z and A-Z.
     *
     * @param integer $length The length of the string.
     * @return string The random string.
     */
    public static function randomStuff(int $length=16):string{
        $characters = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
        $charactersLength = strlen($characters);
        $randomString = '';
        
        for($i=0; $i < $length; $i++){
            $randomString .= $characters[random_int(0, $charactersLength -1)];
        }
        
        return $randomString;
    }
    /**
     * Reads a file of a specified type. Types are json, text, ini, yaml, toml.
     *
     * @param string $file The path to the file.
     * @param string $format The format to read the file as.
     * @return mixed The decoded values of the file.
     */
    public static function multiTypeRead(string $file, string $format):mixed{
        if(!is_file($file)){
            return null;
        }

        if($format === "json"){
            return json::readFile($file);
        }
        elseif($format === "text"){
            return file_get_contents($file);
        }
        elseif($format === "ini"){
            return parse_ini_file($file, true, INI_SCANNER_RAW);
        }
        elseif($format === "yaml"){
            return yaml::parseFile($file);
        }
        elseif($format === "toml"){
            return toml::parseFile($file);
        }
        
        return null;
    }
    /**
     * Writes a file of a specified type, supports the same formats as multiTypeRead().
     *
     * @param string $file The path to the file.
     * @param string $format The format of the file.
     * @param mixed $data The data to put into the file.
     * @param boolean $overwrite Weather to overwrite any existing file.
     * @return boolean Weather the file has been written or not.
     */
    public static function multiTypeWrite(string $file, string $format, mixed $data, bool $overwrite=true):bool{
        if(is_file($file) && !$overwrite){
            return false;
        }

        if($format === "json"){
            return json::writeFile($file, $data);
        }
        elseif($format === "text"){
            if(is_bool($data)){
                $data = $data ? "true" : "false";
            }
            if(!is_string($data) && !is_int($data) && !is_float($data)){
                return false;
            }
            return files::mkFile($file, $data);
        }
        elseif($format === "ini"){
            if(!is_array($data)){
                return false;
            }
            return self::writeIniFile($file, $data);
        }
        elseif($format === "yaml"){
            if(!is_array($data)){
                return false;
            }
            $yaml = yaml::dump($data);
            if(!is_string($yaml)){
                return false;
            }
            return files::mkFile($file, $yaml);
        }
        elseif($format === "toml"){
            if(!is_array($data)){
                return false;
            }
            $toml = toml::arrayToToml($data);
            if(empty($toml)){
                return false;
            }
            return files::mkFile($file, $toml);
        }
        
        return false;
    }
    /**
     * Writes an ini file.
     *
     * @param string $file The path to the file.
     * @param array $data The data to put into the ini file.
     * @param boolean $overwrite Weather to overwrite any existing file.
     * @return boolean Weather the file has been written successfully.
     */
    public static function writeIniFile(string $file, array $data, bool $overwrite=true):bool{
        $ini = "";
        foreach($data as $key => $value){
            if(!is_string($key)){
                continue;
            }

            $type = gettype($value);

            if($type === "boolean"){
                $value = ($value ? "true" : "false");
            }
            elseif(!in_array($type, ["string","integer","double","NULL"])){
                continue;
            }

            $ini .= "$key=$value\n";
        }

        return files::mkFile($file, $ini, "w", $overwrite);
    }
    /**
     * Performs an action on a special setting for a server.
     *
     * @param string $id The id of the server.
     * @param string $setting A settings style value name, see readme string replacements note.
     * @param string $action The action to perform on the setting, can be read, write, isset, unset.
     * @param mixed $value The value if the action is set to write.
     * @param boolean $overwrite Weather to overwrite the value if it is already set.
     * @param boolean $setDefaultOverride Weather to set the new value as a new default value.
     * @return mixed isset, write and unset is boolean indicating success, read is setting value, null is error.
     */
    public static function specialSetting(string $id, string $setting, string $action="read", mixed $value=null, bool $overwrite=false, bool $setDefaultOverride=false):mixed{
        $serverDir = self::serverDir($id);
        if(!is_string($serverDir)){
            return null;
        }

        $serverInfo = self::serverInfo($id);
        if(!is_array($serverInfo)){
            return null;
        }
        
        if(!isset($serverInfo['specialSettings'][$setting]) || !is_array($serverInfo['specialSettings'][$setting])){
            return null;
        }
        $settingInfo = $serverInfo['specialSettings'][$setting];

        if(!isset($settingInfo['file']) || !is_string($settingInfo['file']) || empty($settingInfo['file'])){
            return null;
        }
        if(!isset($settingInfo['format']) || !is_string($settingInfo['format']) || empty($settingInfo['format'])){
            return null;
        }
        if($settingInfo['format'] !== "text"){
            if(!isset($settingInfo['setting']) || !is_string($settingInfo['setting']) || empty($settingInfo['setting'])){
                return null;
            }
        }

        if($setDefaultOverride){
            $serverInfo['specialSettings'][$setting]['default'] = $value;
            self::setServerInfo($id, $serverInfo);
        }

        $settingFile = self::joinPath($serverDir, $settingInfo['file']);

        if(!is_file($settingFile) && $action !== "write"){
            return null;
        }

        $existingData = [];

        if(is_file($settingFile)){
            $existingData = self::multiTypeRead($settingFile, $settingInfo['format']);
            if(!is_array($existingData)){
                mklog(2, "Failed to read existing config file " . $settingFile);
                return null;
            }
        }

        $result = settings::doAction($existingData, $settingInfo['setting'], $action, $value, $overwrite);

        if($action === "isset"){
            return $result;
        }

        if($action === "write" || $action === "unset"){
            if(!$result){
                mklog(2,"Failed to modify setting " . $settingInfo['setting'] . " in " . $settingFile);
                return null;
            }

            // A single TOML value is changed in place, keeping the file's comments and layout.
            if($action === "write" && $settingInfo['format'] === "toml" && is_file($settingFile)){
                $text = @file_get_contents($settingFile);
                $newText = is_string($text) ? self::setTomlTopLevelValue($text, $settingInfo['setting'], $value) : null;
                if(is_string($newText) && toml::parse($newText) == $existingData){
                    if(!self::writeFileSafely($settingFile, $newText)){
                        mklog(2,"Failed to save " . $settingFile);
                        return null;
                    }
                    return true;
                }
            }

            if(!self::multiTypeWrite($settingFile, $settingInfo['format'], $existingData, true)){
                mklog(2,"Failed to save " . $settingFile);
                return null;
            }

            return true;
        }

        return $result;
    }
    /**
     * Sets a value that is outside any [table] in a TOML file's text, by changing only its line.
     * The line is added at the top if the key isn't there yet.
     *
     * @return string|null The new text, or null if the value isn't a string, number or boolean, or the key is in a table.
     */
    private static function setTomlTopLevelValue(string $text, string $key, mixed $value):?string{
        if(str_contains($key, "/")){
            return null;
        }
        if(is_string($value)){
            $valueText = self::tomlString($value);
        }
        elseif(is_bool($value)){
            $valueText = $value ? "true" : "false";
        }
        elseif(is_int($value)){
            $valueText = (string) $value;
        }
        elseif(is_float($value) && is_finite($value)){
            $valueText = var_export($value, true);
            if(preg_match('/^-?\d+$/', $valueText) === 1){
                $valueText .= ".0";
            }
        }
        else{
            return null;
        }

        $eol = str_contains($text, "\r\n") ? "\r\n" : "\n";
        $lines = preg_split('/\r?\n/', $text);
        $keyPattern = '(?:' . preg_quote($key, '/') . '|"' . preg_quote($key, '/') . '"|\'' . preg_quote($key, '/') . '\')';
        foreach($lines as $i => $line){
            if(preg_match('/^\s*\[/', $line) === 1){
                break;
            }
            if(preg_match('/^(\s*' . $keyPattern . '\s*=\s*)/', $line, $m) === 1){
                $lines[$i] = $m[1] . $valueText;
                return implode($eol, $lines);
            }
        }
        return self::tomlKey($key) . " = " . $valueText . $eol . $text;
    }
    private static function saferEval(string $function):mixed{
        try{
            $result = eval('return ' . $function . ';');
        }
        catch(\Error){
            $result = null;
        }

        return $result;
    }
    /**
     * Compares two versions of a server type: proxies (Velocity, Waterfall, BungeeCord) have their own version numbers such as "4.3.2-SNAPSHOT",
     * other types use Minecraft versions. If a Minecraft comparison can't be made (such as when its release times can't be fetched), the
     * versions are compared as plain version numbers instead.
     *
     * @return integer 1 if v1 is newer, -1 if v2 is newer, 0 when equal.
     */
    public static function compareServerVersions(string $type, string $v1, string $v2):int{
        if(!in_array(strtolower($type), ["velocity", "waterfall", "bungeecord"], true)){
            $comparison = self::compareMinecraftVersions($v1, $v2);
            if($comparison !== -2){
                return $comparison;
            }
        }
        // version_compare puts "4.3.2-SNAPSHOT" after 4.3.1 and before 4.3.2.
        return version_compare($v1, $v2);
    }
    /**
     * Compares two minecraft 1.x.x versions with support for -prex and -rcx and integer versions.
     *
     * @param string $v1 The first version.
     * @param string $v2 The version to compare to the first version.
     * @return integer Returns 1 if v1 is larger, -1 if v2 is larger, 0 when equal, or -2 on error
     */
    public static function compareMinecraftVersions(string $v1, string $v2):int{
        // Check if both are simple integers
        if(ctype_digit($v1) && ctype_digit($v2)){
            return (int)$v1 <=> (int)$v2;
        }
        
        // Check if both are standard version numbers (dots and numbers only)
        $isStandardVersion1 = preg_match('/^[\d.]+$/', $v1);
        $isStandardVersion2 = preg_match('/^[\d.]+$/', $v2);
        
        if($isStandardVersion1 && $isStandardVersion2){
            return version_compare($v1, $v2);
        }
        
        // Anything else
        return minecraft_releases_api::compareVersionsUsingTimes($v1, $v2);
    }
    //Server status
    /**
     * Gets a servers status from communicator / server manager.
     *
     * @param string $id The id of the server.
     * @return array|false The manager stats of the server.
     */
    public static function getServerStats(string $id):array|false{
        if(!self::validateId($id,false)){
            return false;
        }
        
        $result = self::manage($id,"getStats");

        if(!is_array($result) || !isset($result['stats']) || !is_array($result['stats'])){
            return false;
        }

        return $result['stats'];
    }
    /**
     * Pings a local server based on its id, this does not use specialSettings, see readme.
     *
     * @param string $id The id of the server.
     * @param float $timeout The timeout of the ping.
     * @return boolean Weather the ping succeeded or not.
     */
    public static function pingServer(string $id, float $timeout=0.2):bool{
        if(self::validateId($id,false)){
            $serverInfo = self::serverInfo($id);
            return network::ping('127.0.0.1', self::serverPort($id), $timeout);
        }
        return false;
    }
    /**
     * Gets the state of a given minecraft server.
     *
     * @param string $id The server id.
     * @return string The state of the minecraft server, or unknown on error.
     */
    public static function serverStatus(string $id):string{
        $result = self::getServerStats($id);
        if($result !== false){
            return $result['state'];
        }
        return 'unknown';
    }
    /**
     * Uses server stats newoutput to mirror the output of a server.
     *
     * @param string $id The id of the server.
     * @param integer $interval How quickly to update the output, this must be above 0.
     * @param integer $checks How many intervals to run until the function returns, 0 means no limit, be careful with this.
     * @return void
     */
    public static function mirrorConsole(string $id, int $interval=1, int $checks=0){
        $count = 0;

        if($interval < 1){
            return;
        }

        while(true){
            $stats = self::getServerStats($id);

            if(is_array($stats) && isset($stats['newoutput']) && is_string($stats['newoutput'])){
                echo $stats['newoutput'];
            }

            if($count > $checks){
                return;
            }

            sleep($interval);

            if($checks){
                $count ++;
            }
        }
    }
    /**
     * Very similar to manage() but returns the value of success from the response.
     *
     * @param string $id The id of the server.
     * @param string $action The command to send to the server manager.
     * @param string $extra Any extra information the command needs.
     * @return boolean
     */
    public static function manageSuccess(string $id, string $action, mixed $extra=null):bool{
        $result = self::manage($id, $action, $extra);

        if(!is_array($result) || !isset($result['success']) || !$result['success']){
            return false;
        }

        return true;
    }

    //Manager
    //Run from client
    /**
     * Sends a command to the server manager, see readme.
     *
     * @param string $id The id of the minecraft server.
     * @param string $action The command to send to the server manager.
     * @param mixed $extra Any extra data the command needs.
     * @return array|false Returns the response from the server manager or false on failure.
     */
    public static function manage(string $id, string $action, mixed $extra=null):array|false{
        if(!self::validateId($id, true)){
            return false;
        }

        $result = communicator_client::customAction("mcservers", "manage", [$id, $action, $extra]);

        if(!is_array($result)){
            mklog(2, "Manager error: Failed to contact manager");
            return false;
        }

        if(isset($result['error']) && is_string($result['error'])){
            mklog(2, "Manager error: " . $result['error']);
        }

        return $result;
    }

    //Run by communicator
    /**
     * @internal
     */
    public static function manager_start():void{
        $backtrace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 3);
        if(!isset($backtrace[2]['class']) || $backtrace[2]['class'] !== "communicator_server"){
            mklog(1, 'You cannot call manager_start outside of communicator_server');
            return;
        }

        if(settings::read("autostartMainServers")){
            $mainServers = settings::read("mainServers");
            if(is_array($mainServers)){
                self::$bypassCommunicatorRunRequrement = true;
                foreach($mainServers as $server){
                    self::manager_run($server, "start");
                }
                self::$bypassCommunicatorRunRequrement = false;
            }
        }
    }
    /**
     * @internal
     */
    public static function manager_repeat():void{
        $backtrace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 3);
        if(!isset($backtrace[2]['class']) || $backtrace[2]['class'] !== "communicator_server"){
            mklog(1, 'You cannot call manager_repeat outside of communicator_server');
            return;
        }

        self::$bypassCommunicatorRunRequrement = true;
        foreach(self::$serverStats as $id => $serverStats){
            if((time() - $serverStats['lastPingCheck']) > 60){
                self::manager_pings($id);
            }

            self::manager_run($id, "thisIsNotAnAction"); //get server to update info
            self::manager_drainOutput($id);
        }

        // enforce-whitelist is set once a running server has saved its server.properties after "whitelist on/off".
        foreach(self::$pendingWhitelistSettings as $pendingId => $pending){
            if(time() >= $pending['due']){
                unset(self::$pendingWhitelistSettings[$pendingId]);
                if(!self::setWhitelistEnabled((string) $pendingId, $pending['enabled'])){
                    mklog(2, "Failed to save the whitelist settings of server " . $pendingId);
                }
            }
        }

        if(time() - self::$lastAutoBackupCheck >= 30){
            self::$lastAutoBackupCheck = time();
            self::manager_scheduleAutoBackups();
        }
        self::manager_runBackupJobs();
        self::manager_reapCreateWorkers();
        if(PHP_OS_FAMILY === "Windows" && time() - self::$lastOnlineOnlyCheck >= 600){
            self::$lastOnlineOnlyCheck = time();
            self::manager_onlineOnlyBackups();
        }

        self::$bypassCommunicatorRunRequrement = false;

        if(time() - self::$lastMoveTick >= 5){
            self::$lastMoveTick = time();
            self::moveTick();
        }
    }
    /**
     * @internal
     */
    public static function manager_stop():void{
        $backtrace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 3);
        if(!isset($backtrace[2]['class']) || $backtrace[2]['class'] !== "communicator_server"){
            mklog(1, 'You cannot call manager_stop outside of communicator_server');
            return;
        }

        mklog(1, "Waiting for minecraft server processes to exit");


        foreach(self::$serverStats as $id => $stats){
            if($stats['state'] === "online"){
                self::$bypassCommunicatorRunRequrement = true;
                self::manager_run($id, "stop");
                self::$bypassCommunicatorRunRequrement = false;
            }
        }

        while(true){
            self::$bypassCommunicatorRunRequrement = true;
            foreach(array_keys(self::$serverStats) as $id){
                self::manager_run($id, "thisIsNotAnAction"); //get server to update info

                // A server that was still starting when the manager was told to stop.
                if(self::$serverStats[$id]['state'] === "online"){
                    self::manager_run($id, "stop");
                }

                if(self::$serverStats[$id]['state'] === "stopped"){
                    unset(self::$serverStats[$id]);
                }
            }
            self::$bypassCommunicatorRunRequrement = false;

            if(empty(self::$serverStats)){
                break;
            }

            sleep(2);
        }
    }
    /**
     * @internal
     */
    public static function communicatorServerThingsToDo():array{
        return [
            [
                "type" => "startup",
                "function" => 'mcservers::manager_start()'
            ],
            [
                "type" => "repeat",
                "interval" => 5,
                "function" => 'mcservers::manager_repeat()'
            ],
            [
                "type" => "shutdown",
                "function" => 'mcservers::manager_stop()'
            ],
        ];
    }
    /**
     * @internal
     */
    public static function communicatorServerActions():array{
        return [
            "manage" => [
                "function" => "mcservers::nodeCall",
                "args" => ["manage", "--0", "--1", "--2"],
                "defArgs" => [2 => null]
            ],
            "getManagerStates" => [
                "function" => "mcservers::nodeCall",
                "args" => ["getManagerStates", "--0"],
                "defArgs" => [0 => false]
            ],
            "listVersions" => [
                "function" => "mcservers::nodeCall",
                "args" => ["listVersions", "--0", "--1", "--2", "--3"],
                "defArgs" => [1 => null, 2 => null, 3 => false]
            ],
            "listSpecialVersions" => [
                "function" => "mcservers::nodeCall",
                "args" => ["listSpecialVersions", "--0", "--1", "--2"],
                "defArgs" => [2 => null]
            ],
            "listChannels" => [
                "function" => "mcservers::nodeCall",
                "args" => ["listChannels", "--0"]
            ],
            "whitelists" => [
                "function" => "mcservers::nodeCall",
                "args" => ["whitelists"]
            ],
            "commonSettings" => [
                "function" => "mcservers::nodeCall",
                "args" => ["commonSettings", "--0"]
            ],
            "memoryOverview" => [
                "function" => "mcservers::nodeCall",
                "args" => ["memoryOverview"]
            ],
            "backupOverview" => [
                "function" => "mcservers::nodeCall",
                "args" => ["backupOverview", "--0"]
            ],
            "setAutoBackupSettings" => [
                "function" => "mcservers::nodeCall",
                "args" => ["setAutoBackupSettings", "--0", "--1"]
            ],
            "deleteBackup" => [
                "function" => "mcservers::nodeCall",
                "args" => ["deleteBackup", "--0", "--1"]
            ],
            "setBackupStorage" => [
                "function" => "mcservers::nodeCall",
                "args" => ["setBackupStorage", "--0", "--1", "--2"]
            ],
            "lookupPlayer" => [
                "function" => "mcservers::nodeCall",
                "args" => ["lookupPlayer", "--0"]
            ],
            "serverInfo" => [
                "function" => "mcservers::nodeCall",
                "args" => ["serverInfo", "--0"]
            ],
            "serverDir" => [
                "function" => "mcservers::nodeCall",
                "args" => ["serverDir", "--0"],
                "defArgs" => [0 => ""]
            ],
            "deleteServer" => [
                "function" => "mcservers::nodeCall",
                "args" => ["deleteServer", "--0", true]
            ],
            "deleteServerResult" => [
                "function" => "mcservers::nodeCall",
                "args" => ["deleteServerResult", "--0"]
            ],
            "createServer" => [
                "function" => "mcservers::nodeCall",
                "args" => ["createServer", "--0", "--1"],
                "defArgs" => [0 => [], 1 => []]
            ],
            "updateServer" => [
                "function" => "mcservers::nodeCall",
                "args" => ["updateServer", "--0", "--1", "--2"],
                "defArgs" => [1 => [], 2 => false]
            ],
            "whatIsTheStartCommand" => [
                "function" => "mcservers::nodeCall",
                "args" => ["whatIsTheStartCommand", "--0"]
            ],
            "serverPropertiesFileInfo" => [
                "function" => "mcservers::nodeCall",
                "args" => ["serverPropertiesFileInfo"]
            ],
            "parseServerPropertiesFile" => [
                "function" => "mcservers::nodeCall",
                "args" => ["parseServerPropertiesFile", "--0"]
            ],
            "writeServerPropertiesFile" => [
                "function" => "mcservers::nodeCall",
                "args" => ["writeServerPropertiesFile", "--0", "--1"]
            ],
            "listContents" => [
                "function" => "mcservers::nodeCall",
                "args" => ["listContents", "--0", "--1"]
            ],
            "contentUpdates" => [
                "function" => "mcservers::nodeCall",
                "args" => ["contentUpdates", "--0", "--1"]
            ],
            "updateContent" => [
                "function" => "mcservers::nodeCall",
                "args" => ["updateContent", "--0", "--1", "--2", "--3"],
                "defArgs" => [3 => false]
            ],
            "deleteContent" => [
                "function" => "mcservers::nodeCall",
                "args" => ["deleteContent", "--0", "--1", "--2"]
            ],
            "linkContent" => [
                "function" => "mcservers::nodeCall",
                "args" => ["linkContent", "--0", "--1", "--2", "--3"]
            ],
            "unlinkContent" => [
                "function" => "mcservers::nodeCall",
                "args" => ["unlinkContent", "--0", "--1", "--2"]
            ],
            "addModrinthContentToServer" => [
                "function" => "mcservers::nodeCall",
                "args" => ["addModrinthContentToServer", "--0", "--1", "--2", "--3"]
            ],
            "editServerPropertiesFile" => [
                "function" => "mcservers::nodeCall",
                "args" => ["editServerPropertiesFile", "--0", "--1"]
            ],
            "createServerOn" => [
                "function" => "mcservers::createServerOn",
                "args" => ["--0", "--1", "--2"]
            ],
            "creationStatus" => [
                "function" => "mcservers::creationStatusOn",
                "args" => ["--0"]
            ],
            "listRetiredServers" => [
                "function" => "mcservers::listRetiredServers",
                "args" => []
            ],
            "deleteRetiredBackups" => [
                "function" => "mcservers::deleteRetiredBackups",
                "args" => ["--0"]
            ],
            "freeRetiredId" => [
                "function" => "mcservers::freeRetiredId",
                "args" => ["--0"]
            ],
            "recommendedSpecialVersion" => [
                "function" => "mcservers::nodeCall",
                "args" => ["recommendedSpecialVersion", "--0", "--1"]
            ],
            "nodeLocal" => [
                "function" => "mcservers::nodeLocal",
                "args" => ["--0", "--1"]
            ],
            "listNodes" => [
                "function" => "mcservers::listNodes",
                "args" => []
            ],
            "moveServer" => [
                "function" => "mcservers::moveServer",
                "args" => ["--0", "--1"]
            ],
            "moveStatus" => [
                "function" => "mcservers::moveStatus",
                "args" => ["--0"],
                "defArgs" => [0 => ""]
            ],
            "saveNode" => [
                "function" => "mcservers::saveNode",
                "args" => ["--0", "--1", "--2", "--3"]
            ],
            "removeNode" => [
                "function" => "mcservers::removeNode",
                "args" => ["--0"]
            ],
            "serverNode" => [
                "function" => "mcservers::serverNode",
                "args" => ["--0"]
            ],
            "nodeFiles" => [
                "function" => "mcservers::nodeFiles",
                "args" => ["--0", "--1", "--2", "--3"],
                "defArgs" => [3 => null]
            ],
        ];
    }

    //Run by manage
    /**
     * @internal
     */
    public static function manager_run(string $id, string $action, mixed $extra=null):array{
        $backtrace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 3);
        if(!isset($backtrace[2]['class']) || $backtrace[2]['class'] !== "communicator_server"){
            if(!self::$bypassCommunicatorRunRequrement){
                mklog(1, 'You cannot call manager_repeat outside of communicator_server');
                return [];
            }
        }
        if(!self::validateId($id, false)){
            return [
                'success' => false,
                'error' => "Invalid server ID"
            ];
        }

        if(!isset(self::$localServerStats[$id])){
            self::$localServerStats[$id] = [
                "proc" => null,
                "pipes" => [],
                "backupProc" => null,
                "backupPipes" => [],
                "backupName" => null,
                "backupFile" => null,
                "lastBackupExit" => null,
                "prerun" => false,
                "gamePortSince" => null,
                "startSettings" => null
            ];
        }
        if(!isset(self::$serverStats[$id])){
            self::$serverStats[$id] = [
                "state" => "stopped",

                "pid" => "unknown",
                "cpu" => 0,
                "memory" => 0,

                "newoutput" => "",

                "lastStart" => 0,
                "lastStop" => 0,

                //Only done in repeat
                "lastPingResult" => false,
                "lastRconPingResult" => false,
                "lastPingCheck" => 0,
            ];
        }
        if(!isset(self::$serverPropertiesCache[$id])){
            self::$serverPropertiesCache[$id] = [
                'properties' => [],
                'time' => 0
            ];
        }

        $serverStats = &self::$serverStats[$id];
        $localServerStats = &self::$localServerStats[$id];

        $serverDir = self::serverDir($id);
        if(!is_string($serverDir)){
            return [
                'success' => false,
                'error' => "Unable to get server directory"
            ];
        }

        $serverInfo = self::serverInfo($id);
        if(!is_array($serverInfo)){
            return [
                'success' => false,
                'error' => "Unable to read server info"
            ];
        }

        if(in_array($action, ["start", "backup", "queueBackup", "queueRestart", "queueRestore", "queueUpdate", "setSettings", "whitelistSet", "proxySaveRoutes", "proxyFix", "proxyServerFix", "proxySetServerIp"], true) && self::moveLockInfo($id) !== null){
            return [
                'success' => false,
                'error' => "Server " . $id . " is being moved to another PC"
            ];
        }
        // A process installing an update that is still going, even if this server manager was restarted since it was started.
        if(in_array($action, ["start", "backup", "queueBackup", "queueRestart", "queueRestore", "queueUpdate"], true) && self::updateLockInfo($id) !== null){
            return [
                'success' => false,
                'error' => "Server " . $id . " is being updated"
            ];
        }

        if($action === "start" && $extra === "prerun"){
            if($serverInfo['setup']['startServerToMakeConfigFiles']){
                if(network::ping("127.0.0.1", $serverInfo['spec']['defaultPort'], 0.100)){
                    return [
                        'success' => false,
                        'error' => 'Port already in use'
                    ];
                }
                $localServerStats['prerun'] = $serverInfo['spec']['defaultPort'];
            }
            else{
                echo "Server " . $id . " cannot be run in prerun mode";
            }
        }

        if(isset($serverInfo['spec']['hasPropertiesFile'])){
            if($serverInfo['spec']['hasPropertiesFile']){
                if(time() - self::$serverPropertiesCache[$id]['time'] > 60){
                    self::$serverPropertiesCache[$id]['properties'] = self::parseServerPropertiesFile($id);
                    if(!is_array(self::$serverPropertiesCache[$id]['properties'])){
                        mklog(2, "Failed to read server properties file for server " . $id);
                        self::$serverPropertiesCache[$id]['properties'] = [];
                    }
                    self::$serverPropertiesCache[$id]['time'] = time();
                }
                $serverPropertiesFile = self::$serverPropertiesCache[$id]['properties'];
            }
        }

        //Update logs here so newoutput is in order, also done by the repeat so the console history is complete when nobody is watching
        if($action === "getStats" || $action === "thisIsNotAnAction"){
            self::manager_readConsoleLog($id, $serverDir);
        }

        //Get process status
        $processStats = ['running'=>false, 'pid'=>"unknown"];
        if(is_resource($localServerStats['proc'])){
            $processStats = proc_get_status($localServerStats['proc']);
        }

        $backupProcessStats = ['running'=>false, 'pid'=>"unknown"];
        if(is_resource($localServerStats['backupProc'])){
            $backupProcessStats = proc_get_status($localServerStats['backupProc']);
        }

        //Check if process needs to be closed
        if(!$processStats['running']){
            if(is_resource($localServerStats['proc'])){
                if($serverStats['state'] !== "stopping"){
                    $serverStats['newoutput'] .= self::manager_message(3, "Minecraft process unexpectedly stopped", $id);
                }
                foreach($localServerStats['pipes'] as &$pipe){
                    @fclose($pipe);
                    unset($pipe);
                }
                $exitCode = proc_close($localServerStats['proc']);
                $localServerStats['proc'] = null;

                $localServerStats['prerun'] = false;

                $serverStats['newoutput'] .= self::manager_message(2, "Minecraft process closed (" . $exitCode . ")", $id);

                $serverStats['lastStop'] = time();
                $serverStats['pid'] = "unknown";
                $serverStats['cpu'] = 0;
                $serverStats['memory'] = 0;
                $serverStats['state'] = "stopped";
            }
        }

        if(!$backupProcessStats['running']){
            if(is_resource($localServerStats['backupProc'])){
                foreach($localServerStats['backupPipes'] as &$pipe){
                    @fclose($pipe);
                    unset($pipe);
                }
                $backupExitCode = proc_close($localServerStats['backupProc']);
                $localServerStats['backupProc'] = null;
                $localServerStats['lastBackupExit'] = $backupExitCode;
                $serverStats['newoutput'] .= self::manager_message(($backupExitCode ? 3 : 1), "Backup process closed (" . $backupExitCode . ")", $id);
                $serverStats['state'] = "stopped";
                self::manager_backupProcessFinished($id, $backupExitCode === 0);
            }
        }

        //Update PID if needed
        if($serverStats['pid'] === "unknown" && $processStats['running'] && is_int($processStats['pid'])){
            $serverStats['pid'] = mcservers::getRootJavaProcess($processStats['pid']);
        }

        if($serverStats['state'] === "starting" || $serverStats['state'] === "stopping" || ($serverStats['state'] !== "online" && ($serverStats['lastPingResult'] || $serverStats['lastRconPingResult']))){
            self::manager_pings($id);
        }

        if($serverStats['lastPingResult'] && $serverStats['state'] === "starting"){
            // Minecraft only starts RCON once it has finished loading, so when RCON is on it is what says the server is online,
            // the game port opens near the start of loading. Without a password Minecraft leaves RCON off, whatever enable-rcon says.
            $rconrequired = !is_int($localServerStats['prerun'])
                && ($serverPropertiesFile['enable-rcon'] ?? "") === "true"
                && trim((string) ($serverPropertiesFile['rcon.password'] ?? "")) !== "";

            if($rconrequired && !$serverStats['lastRconPingResult']){
                // If RCON still isn't answering 2 minutes after the game port opened, use the game port like servers without RCON.
                $localServerStats['gamePortSince'] = $localServerStats['gamePortSince'] ?? time();
                if(time() - $localServerStats['gamePortSince'] >= 120){
                    $serverStats['newoutput'] .= self::manager_message(2, "RCON hasn't answered for 2 minutes, so the game port answering is used to tell the server is online instead, check enable-rcon, rcon.port and rcon.password in server.properties", $id);
                    $rconrequired = false;
                }
            }

            if($rconrequired){
                if($serverStats['lastRconPingResult']){
                    $serverStats['newoutput'] .= self::manager_message(1, "Minecraft server online (Rcon)", $id);
                    $serverStats['state'] = "online";
                }
            }
            else{
                $serverStats['newoutput'] .= self::manager_message(1, "Minecraft server online" . (is_int($localServerStats['prerun']) ? " (Prerun)" : ""), $id);
                $serverStats['state'] = "online";
            }
        }

        //////////

        if($action === "getStats"){
            //Get process usages
            if($serverStats['pid'] !== "unknown"){
                if($processStats['running']){
                    $serverStats['memory'] = sysenv::processMemory((int) $serverStats['pid']) ?? 0;
                    $serverStats['cpu'] = sysenv::processCpuUsage((int) $serverStats['pid']) ?? 0;
                }
            }


            self::manager_drainOutput($id);
            $newServerStats = self::$serverStats[$id];

            if(is_array($extra) && ($extra['console'] ?? true) === false){
                // Only the stats are wanted, the console is left for the pages showing it.
                $console = ['lines' => [], 'cursor' => self::manager_consoleSince($id, PHP_INT_MAX)['cursor']];
                $newServerStats['console'] = $console;
            }
            elseif(is_array($extra) && isset($extra['since']) && is_numeric($extra['since'])){
                // Each page keeps its own place in the console, so several can show it at once: the lines after
                // console line "since", and the number to ask from next time. 0 gets the latest lines kept (up to 1000).
                $console = self::manager_consoleSince($id, (int) $extra['since']);
                $newServerStats['console'] = $console;
            }
            else{
                // Callers that don't say get everything since the last caller that didn't say, as before.
                self::$consoleBuffers[$id]['legacyCursor'] = self::$consoleBuffers[$id]['legacyCursor'] ?? 0;
                $console = self::manager_consoleSince($id, self::$consoleBuffers[$id]['legacyCursor']);
                self::$consoleBuffers[$id]['legacyCursor'] = $console['cursor'];
            }
            $newServerStats['newoutput'] = $console['lines'] === [] ? "" : implode("\n", $console['lines']) . "\n";
            $newServerStats['backupJob'] = self::backupJobSummary($id);

            return [
                'success' => true,
                'stats' => $newServerStats
            ];
        }
        elseif($action === "start"){
            if($serverStats['state'] !== "stopped" || $serverStats['lastPingResult'] || $serverStats['lastRconPingResult'] || is_resource($localServerStats['proc']) || is_resource($localServerStats['backupProc'])){
                return [
                    'success' => false,
                    'error' => "The server cannot be started"
                ];
            }

            if(!(is_int($serverInfo['run']['exactJavaVersion'] ?? null) && $serverInfo['run']['exactJavaVersion'] > 0) && !is_int($serverInfo['run']['minJavaVersion'] ?? null)){
                self::manager_message(2, "It is unknown what java version this server requires", $id);
            }

            // A missing Java is installed now when nobody needs to be asked for anything, as the manager runs in the background.
            if(!$serverInfo['run']['customArgsOverwriteRun'] && self::javaExecutable($serverInfo, false) === null){
                if(self::canInstallJavaUnattended()){
                    $serverStats['newoutput'] .= self::manager_message(1, "Installing the Java this server needs" . self::javaNeededText($serverInfo) . ", other servers' consoles pause until it is done", $id);
                    self::javaExecutable($serverInfo, true);
                }
                else{
                    $serverStats['newoutput'] .= self::manager_message(2, "Not installing Java automatically as sudo needs a password here, install it in PHP-CLI with: timetest e_java::install(" . self::javaToInstall($serverInfo) . ")", $id);
                }
            }

            if(($serverInfo['version']['type'] ?? null) === "velocity"){
                $repairedHosts = self::repairVelocityToml($id);
                if($repairedHosts === null){
                    $serverStats['newoutput'] .= self::manager_message(2, "velocity.toml couldn't be read or repaired", $id);
                }
                elseif($repairedHosts !== []){
                    $serverStats['newoutput'] .= self::manager_message(2, "Repaired the forced hosts in velocity.toml, which an older toml package had saved wrongly: " . implode(", ", $repairedHosts), $id);
                }
            }
            if($extra !== "prerun"){
                $repaired = self::repairRconProperties($id, $serverInfo);
                if($repaired !== []){
                    $serverStats['newoutput'] .= self::manager_message(2, "server.properties had lost its RCON settings, so mcservers couldn't tell when the server is online, set them again: " . implode(", ", $repaired), $id);
                }
            }
            // What it starts with, so a later change that needs a restart can be spotted (Minecraft rewrites server.properties itself as it starts).
            $localServerStats['startSettings'] = $extra === "prerun" ? null : self::proxyRelevantSettings($id);

            // Read server.properties again, it may have been changed while the server was stopped.
            if(($serverInfo['spec']['hasPropertiesFile'] ?? false) === true){
                $properties = self::parseServerPropertiesFile($id);
                self::$serverPropertiesCache[$id] = ['properties' => is_array($properties) ? $properties : [], 'time' => time()];
            }
            $localServerStats['gamePortSince'] = null;

            $runString = self::manager_makeRunCommand($serverInfo, $serverDir);
            if($runString === null){
                $needs = self::javaNeededText($serverInfo);
                $error = $needs === "" ? "The server needs Java, which is not installed" : "The Java this server needs is not installed" . $needs;
                $serverStats['newoutput'] .= self::manager_message(3, $error, $id);
                return [
                    'success' => false,
                    'error' => $error
                ];
            }

            // A server started for the first time has no log yet, so the console shows its log from the first line once it appears.
            $logFile = self::joinPath($serverDir, "logs", "latest.log");
            if(!is_file($logFile)){
                self::manager_readNewLogLines($logFile, true);
            }

            $descriptorspec[0] = ['pipe', 'r'];
            if(settings::read('hideServerStdx')){
                $descriptorspec[1] = ['file', self::nullDevice(), 'w'];
                $descriptorspec[2] = ['file', self::nullDevice(), 'w'];
            }

            $localServerStats['proc'] = proc_open(
                $runString,
                $descriptorspec,
                $localServerStats['pipes'],
                $serverDir,
                null,
                (settings::read("openServersInNewWindow") ? ["create_new_console"=>true] : [])
            );

            if(!is_resource($localServerStats['proc'])){
                $serverStats['newoutput'] .= self::manager_message(3, "Failed to start Minecraft server process", $id);
                return [
                    'success' => false,
                    'error' => "Failed to open the server process"
                ];
            }

            $serverStats['newoutput'] .= self::manager_message(1, "Started Minecraft server process", $id);
            $serverStats['state'] = "starting";
            $serverStats['lastStart'] = time();
            self::setAutoBackupState($id, "usedSinceBackup", true);

            return [
                'success' => true
            ];
        }
        elseif($action === "stop"){
            if($serverStats['state'] !== "online" || !$processStats['running']){
                return [
                    'success' => false,
                    'error' => "The server is not running"
                ];
            }

            $stopstring = "stop";
            if(isset($serverInfo['run']['stopCommand']) && is_string($serverInfo['run']['stopCommand']) && !empty($serverInfo['run']['stopCommand'])){
                $stopstring = $serverInfo['run']['stopCommand'];
            }

            if(!self::manager_sendCommandToServer($id, $stopstring)){
                $serverStats['newoutput'] .= self::manager_message(2, "Failed to send stop command to server", $id);
                return [
                    'success' => false,
                    'error' => "Failed to send stop command"
                ];
            }

            $serverStats['newoutput'] .= self::manager_message(1, "Sent stop command to server", $id);
            $serverStats['state'] = "stopping";
            return [
                'success' => true,
            ];
        }
        elseif($action === "sendCommand"){
            if(!is_string($extra) || empty($extra)){
                return [
                    'success' => false,
                    'error' => "Empty command"
                ];
            }

            if(!self::manager_sendCommandToServer($id, $extra)){
                $serverStats['newoutput'] .= self::manager_message(2, "Failed to send command", $id);
                return [
                    'success' => false,
                    'error' => "Failed to send command"
                ];
            }

            $serverStats['newoutput'] .= self::manager_message(1, "Sent command to server", $id);
            return [
                'success' => true,
            ];
        }
        elseif($action === "backup"){
            if($serverStats['state'] !== "stopped" || is_resource($localServerStats['backupProc']) || is_resource($localServerStats['proc'])){
                return [
                    'success' => false,
                    'error' => "The server is not in the stopped state"
                ];
            }

            $backupName = (is_string($extra) && $extra !== "") ? $extra : self::backupName("manual");
            if(!self::validBackupName($backupName)){
                return [
                    'success' => false,
                    'error' => "Invalid backup name"
                ];
            }

            $backupsPath = self::settingPath("backupsPath");
            if(!is_string($backupsPath)){
                return [
                    'success' => false,
                    'error' => "Failed to read backupsPath setting"
                ];
            }

            $backupNameFile = self::joinPath($backupsPath, $id, $backupName);

            // The .json is from older versions, which saved the server's settings next to the rar as well as in it.
            if(@unlink($backupNameFile . ".7z") | @unlink($backupNameFile . ".rar") | @unlink($backupNameFile . ".json")){
                mklog(1, 'Overwriting backup ' . $backupName . ' of server ' . $id);
            }
            else{
                mklog(1, 'Creating backup ' . $backupName . ' of server ' . $id);
            }

            if(!self::ensureDir(dirname($backupNameFile))){
                return [
                    'success' => false,
                    'error' => "Failed to create the backups folder"
                ];
            }

            $format = self::backupFormat();
            // 7z at level 3 (fast): about as quick as RAR's default, a world's region files are compressed already.
            $command = $format === "rar" ? e_rar::createCmd($serverDir, $backupNameFile . ".rar") : (class_exists('e_7zip') ? e_7zip::createCmd($serverDir, $backupNameFile . ".7z", 3) : null);
            if(!is_string($command)){
                return [
                    'success' => false,
                    'error' => $format === "rar" ? "Failed to get rar command, is RAR installed?" : "7zip isn't installed on this PC, it is needed to make backups"
                ];
            }

            $localServerStats['backupProc'] = proc_open(
                $command,
                [0 => ['pipe', 'r'], 1 => ['file', self::nullDevice(), 'w']],
                $localServerStats['backupPipes']
            );

            if(!is_resource($localServerStats['backupProc'])){
                $serverStats['newoutput'] .= self::manager_message(3, "Failed to start Backup process", $id);
                return [
                    'success' => false,
                    'error' => "Failed to start backup process"
                ];
            }

            $localServerStats['backupName'] = $backupName;
            $localServerStats['backupFile'] = $backupNameFile . "." . $format;

            $serverStats['newoutput'] .= self::manager_message(1, "Backup process started (" . $backupName . ")", $id);
            $serverStats['state'] = "backup";
            return [
                'success' => true,
                'name' => $backupName
            ];
        }
        elseif($action === "queueBackup"){
            // A backup that stops the server first if it is running (warning the players), and starts it again afterwards.
            // delaySeconds: back up this long from now, whether or not the server is running.
            // warnSeconds (when there's no delaySeconds): how long running servers' players are warned first, 10 by default.
            // message: said to players as the first warning instead of the standard one.
            $name = (is_array($extra) && is_string($extra['name'] ?? null) && $extra['name'] !== "") ? $extra['name'] : self::backupName("manual");
            if(!self::validBackupName($name)){
                return [
                    'success' => false,
                    'error' => "Invalid backup name, use letters, numbers, - and _"
                ];
            }
            if(isset(self::$backupJobs[$id])){
                return [
                    'success' => false,
                    'error' => "A backup of this server is already waiting or in progress"
                ];
            }

            if(is_array($extra) && is_numeric($extra['delaySeconds'] ?? null)){
                $delay = (int) $extra['delaySeconds'];
            }
            else{
                $warnSeconds = (is_array($extra) && is_numeric($extra['warnSeconds'] ?? null)) ? (int) $extra['warnSeconds'] : 10;
                $delay = $serverStats['state'] === "stopped" ? 0 : $warnSeconds;
            }
            $delay = min(max($delay, 0), 7 * 86400);

            // One line of plain text, as it is sent to the server console after "say".
            $message = (is_array($extra) && is_string($extra['message'] ?? null)) ? trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $extra['message'])) : "";
            // At most 200 characters, without needing the mbstring extension (not on by default on Windows) or cutting a character in half.
            $message = preg_match('/^.{0,200}/su', $message, $match) === 1 ? $match[0] : substr($message, 0, 200);

            self::$backupJobs[$id] = self::newBackupJob($name, false, $delay, $message);
            self::$backupJobs[$id]['warnOnly'] = !(is_array($extra) && is_numeric($extra['delaySeconds'] ?? null));
            $serverStats['newoutput'] .= self::manager_message(1, "Backup " . $name . ($delay > 0 ? " in " . self::durationText($delay) : "") . " queued", $id);
            if($serverStats['state'] === "online" && $delay > 0){
                self::manager_sendBackupWarnings($id, $delay);
            }
            return [
                'success' => true,
                'name' => $name
            ];
        }
        elseif($action === "queueRestore"){
            // Puts one of this server's backups on this PC back in place of its files: it is stopped first if it is running (warning the players),
            // optionally backed up as it is now (a backup by hand), then the backup is extracted next to it and swapped in, and it is started again if it was running.
            // extra: ['backup' => backup name, 'backupFirst' => true, 'keepBackup' => true, 'warnSeconds' => 10]
            $name = (is_array($extra) && is_string($extra['backup'] ?? null)) ? $extra['backup'] : "";
            $backupsPath = self::settingPath("backupsPath");
            $archive = is_string($backupsPath) ? (self::backupArchive(self::joinPath($backupsPath, $id), $name) ?? "") : "";
            if($archive === ""){
                return [
                    'success' => false,
                    'error' => "There is no backup called " . $name . " of this server on this PC"
                ];
            }
            if(isset(self::$backupJobs[$id])){
                return [
                    'success' => false,
                    'error' => "A backup, restart or restore of this server is already waiting or in progress"
                ];
            }
            if(!in_array($serverStats['state'], ["stopped", "online"], true)){
                return [
                    'success' => false,
                    'error' => "The server is " . $serverStats['state'] . ", it can be restored when it is stopped or online"
                ];
            }
            // Checked now (with a made up folder) rather than once the server has been stopped.
            $canExtract = self::backupExtractCommand($archive, sys_get_temp_dir());
            if(is_array($canExtract)){
                return [
                    'success' => false,
                    'error' => $canExtract['error']
                ];
            }
            $warnSeconds = (is_array($extra) && is_numeric($extra['warnSeconds'] ?? null)) ? min(max((int) $extra['warnSeconds'], 0), 3600) : 10;
            $delay = $serverStats['state'] === "online" ? $warnSeconds : 0;

            $job = self::newBackupJob($name, false, $delay, "", "restore");
            $job['backupFirst'] = !is_array($extra) || ($extra['backupFirst'] ?? true) !== false;
            $job['keepBackup'] = !is_array($extra) || ($extra['keepBackup'] ?? true) !== false;
            $job['beforeName'] = null;
            self::$backupJobs[$id] = $job;
            $serverStats['newoutput'] .= self::manager_message(1, "Restoring backup " . $name . ($delay > 0 ? " in " . self::durationText($delay) : "") . " queued", $id);
            if($delay > 0){
                self::manager_sendBackupWarnings($id, $delay);
            }
            return [
                'success' => true
            ];
        }
        elseif($action === "queueUpdate"){
            // Updates the server to another version: it is stopped first if it is running (warning the players), optionally backed up as it is now
            // (a backup by hand), updated, and started again if it was running. Types made with an installer (Forge, NeoForge) are installed
            // by a separate process, as that takes minutes, the others are updated straight away like updateServer().
            // extra: ['version' => Minecraft version, 'specialVersion' => build, 'backupFirst' => true, 'warnSeconds' => 10]
            if(isset(self::$backupJobs[$id])){
                return [
                    'success' => false,
                    'error' => "A backup, restart, restore or update of this server is already waiting or in progress"
                ];
            }
            if(!in_array($serverStats['state'], ["stopped", "online"], true)){
                return [
                    'success' => false,
                    'error' => "The server is " . $serverStats['state'] . ", it can be updated when it is stopped or online"
                ];
            }
            $wanted = ['type' => $serverInfo['version']['type']];
            foreach(['version', 'specialVersion', 'channel'] as $key){
                if(is_array($extra) && (is_string($extra[$key] ?? null) || is_int($extra[$key] ?? null)) && $extra[$key] !== ""){
                    $wanted[$key] = $extra[$key];
                }
            }
            $newVersion = self::makeVersionInfo($wanted);
            if(!is_array($newVersion) || !self::validVersionInfo($newVersion) || !is_array(self::serverTypeInfo($newVersion['type'], $newVersion['version'], $newVersion['specialVersion']))){
                return [
                    'success' => false,
                    'error' => "The version to update to couldn't be found"
                ];
            }
            $typeInfo = self::serverTypeInfo($newVersion['type'], $newVersion['version'], $newVersion['specialVersion']);
            // A build that isn't one of that version's, when its builds can be listed (they can't be while offline).
            // Every build of the version: those of the type's least stable channel, which includes the others.
            $channels = self::listChannels($newVersion['type']);
            $builds = isset($wanted['specialVersion']) ? self::listSpecialVersions($newVersion['type'], $newVersion['version'], is_array($channels) && $channels !== [] ? (string) end($channels) : null) : null;
            if(is_array($builds) && $builds !== [] && !in_array((string) $newVersion['specialVersion'], array_map('strval', $builds), true)){
                return [
                    'success' => false,
                    'error' => $newVersion['specialVersion'] . " isn't a build of " . $newVersion['version']
                ];
            }
            $warnSeconds = (is_array($extra) && is_numeric($extra['warnSeconds'] ?? null)) ? min(max((int) $extra['warnSeconds'], 0), 3600) : 10;
            $delay = $serverStats['state'] === "online" ? $warnSeconds : 0;
            $label = $newVersion['version'] . ($newVersion['specialVersion'] !== "" ? " (" . $newVersion['specialVersion'] . ")" : "");

            $job = self::newBackupJob($label, false, $delay, "", "update");
            $job['version'] = ['version' => $newVersion['version'], 'specialVersion' => $newVersion['specialVersion']];
            $job['installer'] = is_string($typeInfo['setup']['installerFunction'] ?? null);
            $job['backupFirst'] = !is_array($extra) || ($extra['backupFirst'] ?? true) !== false;
            $job['beforeName'] = null;
            self::$backupJobs[$id] = $job;
            $serverStats['newoutput'] .= self::manager_message(1, "Updating to " . $label . ($delay > 0 ? " in " . self::durationText($delay) : "") . " queued", $id);
            if($delay > 0){
                self::manager_sendBackupWarnings($id, $delay);
            }
            return [
                'success' => true
            ];
        }
        elseif($action === "queueRestart"){
            // Stops the server (warning players first) and starts it again. extra: ['warnSeconds' => 10, 'message' => ...]
            if(isset(self::$backupJobs[$id])){
                return [
                    'success' => false,
                    'error' => "A backup or restart of this server is already waiting or in progress"
                ];
            }
            $warnSeconds = (is_array($extra) && is_numeric($extra['warnSeconds'] ?? null)) ? min(max((int) $extra['warnSeconds'], 0), 3600) : 10;
            $delay = $serverStats['state'] === "online" ? $warnSeconds : 0;
            $message = (is_array($extra) && is_string($extra['message'] ?? null)) ? trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $extra['message'])) : "";
            $message = preg_match('/^.{0,200}/su', $message, $match) === 1 ? $match[0] : substr($message, 0, 200);

            self::$backupJobs[$id] = self::newBackupJob("restart", false, $delay, $message, "restart");
            $serverStats['newoutput'] .= self::manager_message(1, "Restart" . ($delay > 0 ? " in " . self::durationText($delay) : "") . " queued", $id);
            if($delay > 0){
                self::manager_sendBackupWarnings($id, $delay);
            }
            return [
                'success' => true
            ];
        }
        elseif($action === "setSettings"){
            if(!is_array($extra)){
                return [
                    'success' => false,
                    'error' => "No settings were given"
                ];
            }
            $result = self::setCommonSettings($id, $extra);
            if(!$result['success']){
                return $result;
            }
            $running = in_array($serverStats['state'], ["online", "starting"], true);
            $result['reloaded'] = false;

            // A running proxy reads its new message and player count with "velocity reload", a new port still needs a restart.
            if($running && $result['changed'] !== [] && self::isProxy($id)){
                $needsRestart = array_diff($result['changed'], ["name", "motd", "maxPlayers"]) !== [];
                if(!$needsRestart && self::manager_sendCommandToServer($id, "velocity reload")){
                    $result['reloaded'] = true;
                    $result['restartNeeded'] = false;
                }
            }
            foreach($result['proxies'] as $proxyId){
                $proxyStats = self::$serverStats[$proxyId] ?? null;
                if(is_array($proxyStats) && in_array($proxyStats['state'] ?? "stopped", ["online", "starting"], true)){
                    self::manager_sendCommandToServer($proxyId, "velocity reload");
                }
            }
            $result['restartNeeded'] = $result['restartNeeded'] && $running;
            if($result['changed'] !== []){
                $serverStats['newoutput'] .= self::manager_message(1, "Settings changed: " . implode(", ", $result['changed']), $id);
            }
            return $result;
        }
        elseif($action === "players"){
            // Who is online, see manager_queryPlayers(), with whether each is on the server's whitelist.
            $type = (string) ($serverInfo['version']['type'] ?? "");
            $isProxy = in_array($type, self::PROXY_TYPES, true);
            $whitelist = self::whitelistInfo($id);
            $result = [
                'success' => true,
                'error' => "",
                'state' => $serverStats['state'],
                'proxy' => $isProxy,
                'canKick' => !$isProxy,
                'canSend' => $isProxy,
                'online' => 0,
                'max' => null,
                'players' => [],
                'servers' => [],
                'whitelist' => is_array($whitelist) ? ['kind' => $whitelist['kind'], 'enabled' => $whitelist['enabled']] : null
            ];
            if($serverStats['state'] !== "online"){
                return $result;
            }
            $answer = self::manager_queryPlayers($id, $serverDir, $isProxy);
            if(is_string($answer)){
                $result['success'] = false;
                $result['error'] = $answer;
                return $result;
            }
            $onList = [];
            foreach(is_array($whitelist) ? $whitelist['players'] : [] as $entry){
                $onList[strtolower($entry['name'])] = $entry['uuid'];
                $onList[$entry['uuid']] = $entry['uuid'];
            }
            foreach($answer['players'] as $player){
                // By UUID, or by name for servers behind a proxy, which see made-up offline UUIDs.
                $listed = $onList[$player['uuid'] ?? ""] ?? $onList[strtolower($player['name'])] ?? null;
                $player['whitelisted'] = is_array($whitelist) ? $listed !== null : null;
                $player['whitelistUuid'] = $listed;
                $result['players'][] = $player;
            }
            usort($result['players'], fn($a, $b) => strcasecmp((string) $a['server'], (string) $b['server']) ?: strcasecmp($a['name'], $b['name']));
            $result['online'] = $answer['online'];
            $result['max'] = $answer['max'];
            if($isProxy){
                // Servers players can be sent to: Velocity's "glist all" leaves out empty ones, its velocity.toml has them all.
                $routes = $type === "velocity" ? self::proxyRoutes($id) : false;
                $servers = array_merge(is_array($routes) ? array_keys($routes['servers']) : [], $answer['servers']);
                $result['servers'] = array_values(array_unique(array_map('strval', $servers)));
            }
            $result['time'] = date("H:i:s", (int) $answer['time']);
            return $result;
        }
        elseif($action === "kickPlayer" || $action === "sendPlayer"){
            // Kicking a player off a server, or sending a proxy's player to another of its servers. extra: ['name', 'reason'] or ['name', 'server']
            $isProxy = in_array((string) ($serverInfo['version']['type'] ?? ""), self::PROXY_TYPES, true);
            $name = is_array($extra) && is_string($extra['name'] ?? null) ? $extra['name'] : "";
            if(!self::commandSafeName($name, 32)){
                return ['success' => false, 'error' => "That isn't a player name"];
            }
            if($serverStats['state'] !== "online"){
                return ['success' => false, 'error' => "The server isn't running"];
            }
            if($action === "kickPlayer"){
                if($isProxy){
                    return ['success' => false, 'error' => "Proxies have no kick command"];
                }
                // One line, so nothing more can be added to the command.
                $reason = trim(preg_replace('/[\x00-\x1F\x7F]+/', " ", is_string($extra['reason'] ?? null) ? $extra['reason'] : "") ?? "");
                $reason = preg_match('/^.{0,200}/su', $reason, $match) === 1 ? $match[0] : "";
                $command = "kick " . $name . ($reason !== "" ? " " . $reason : "");
                $done = "Kicked " . $name . " from the website";
            }
            else{
                $server = is_string($extra['server'] ?? null) ? $extra['server'] : "";
                if(!$isProxy){
                    return ['success' => false, 'error' => "Only proxies can send players to another server"];
                }
                if(!self::commandSafeName($server, 64)){
                    return ['success' => false, 'error' => "That isn't one of the proxy's servers"];
                }
                $command = "send " . $name . " " . $server;
                $done = "Sent " . $name . " to " . $server . " from the website";
            }
            if(!self::manager_sendCommandToServer($id, $command)){
                return ['success' => false, 'error' => "The server's console couldn't be written to"];
            }
            $serverStats['newoutput'] .= self::manager_message(1, $done, $id);
            // The next list is asked for again rather than reusing one from before.
            if(is_array(self::$playerQueries[$id]['result'] ?? null)){
                self::$playerQueries[$id]['result']['time'] = 0.0;
            }
            return ['success' => true, 'error' => ""];
        }
        elseif($action === "whitelistSet"){
            if(!is_array($extra)){
                return [
                    'success' => false,
                    'error' => "Nothing to change was given"
                ];
            }
            $whitelist = self::whitelistInfo($id);
            if($whitelist === false){
                return [
                    'success' => false,
                    'error' => "Server " . $id . " has no whitelist mcservers can change"
                ];
            }
            $running = in_array($serverStats['state'], ["online", "starting"], true);
            $add = is_array($extra['add'] ?? null) ? $extra['add'] : [];
            $remove = is_array($extra['remove'] ?? null) ? $extra['remove'] : [];

            $result = self::editWhitelist($id, $add, $remove);
            if(!$result['success']){
                return $result;
            }
            $done = [];
            if($add !== []){
                $done[] = "added " . implode(", ", array_map(fn($player) => (string) ($player['name'] ?? "?"), $add));
            }
            if($remove !== []){
                $done[] = "removed " . count($remove) . " player" . (count($remove) === 1 ? "" : "s");
            }

            $enabled = $extra['enabled'] ?? null;
            if(is_bool($enabled)){
                $sent = false;
                if($running && $whitelist['kind'] === "server"){
                    // The server saves server.properties from what it has in memory when its whitelist is turned on or off,
                    // so enforce-whitelist (which has no command) is written to the file a few seconds after.
                    $sent = self::manager_sendCommandToServer($id, "whitelist " . ($enabled ? "on" : "off"));
                    if($sent){
                        self::$pendingWhitelistSettings[$id] = ['due' => time() + 5, 'enabled' => $enabled];
                    }
                }
                if(!$sent && !self::setWhitelistEnabled($id, $enabled)){
                    return [
                        'success' => false,
                        'error' => $whitelist['kind'] === "server" ? "Failed to change server.properties, start the server once to make it" : "Failed to change the Global Whitelist plugin's config.properties"
                    ];
                }
                $result['changed'] = true;
                $done[] = "turned " . ($enabled ? "on" : "off");
            }

            // A running server reads its whitelist again, and kicks players no longer on it if enforce-whitelist is on.
            $result['reloaded'] = false;
            if($running && $result['changed']){
                $result['reloaded'] = self::manager_sendCommandToServer($id, $whitelist['kind'] === "server" ? "whitelist reload" : "globalwhitelist reload");
            }
            if($result['changed']){
                $serverStats['newoutput'] .= self::manager_message(1, "Whitelist " . implode(", ", $done), $id);
            }

            $info = self::whitelistInfo($id);
            if(is_array($info) && is_bool($enabled)){
                $info['enabled'] = $enabled;
                $info['enforced'] = $enabled;
            }
            $result['whitelist'] = $info;
            return $result;
        }
        elseif($action === "proxyRoutes"){
            $routes = self::proxyRoutes($id, self::proxyRemoteArg($extra));
            return $routes === false ? ['success' => false, 'error' => "This isn't a Velocity proxy, or its velocity.toml couldn't be read (it is made the first time the proxy starts)"] : ['success' => true, 'routes' => $routes];
        }
        elseif($action === "proxySaveRoutes"){
            if(!is_array($extra) || !is_array($extra['routes'] ?? null)){
                return [
                    'success' => false,
                    'error' => "No routes were given"
                ];
            }
            $default = $extra['default'] ?? null;
            $result = self::setProxyRoutes($id, $extra['routes'], is_array($default) || is_string($default) ? $default : null, is_array($extra['keep'] ?? null) ? $extra['keep'] : [], self::proxyRemoteArg($extra), is_array($extra['serverIps'] ?? null) ? $extra['serverIps'] : []);
            if(!$result['success']){
                return $result;
            }

            // A running proxy picks up the new routes without restarting.
            $result['reloaded'] = false;
            if(in_array($serverStats['state'], ["online", "starting"], true)){
                $result['reloaded'] = self::manager_sendCommandToServer($id, "velocity reload");
            }
            // Servers that were given server-ip=127.0.0.1 while running need a restart for it.
            $result['restartNeeded'] = array_values(array_filter($result['serverIpChanged'], fn($serverId) => (self::$serverStats[$serverId]['state'] ?? "stopped") !== "stopped"));
            $serverStats['newoutput'] .= self::manager_message(1, "Routes saved" . ($result['reloaded'] ? ", reloading the proxy's settings" : ""), $id);
            return $result;
        }
        elseif($action === "proxyChecks"){
            $remote = self::proxyRemoteArg($extra);
            $routes = self::proxyRoutes($id, $remote);
            $startSettings = [];
            $states = [];
            foreach(is_array($routes) ? array_filter($routes['serverIds']) : [] as $serverId){
                if(!self::validateId((string) $serverId, false)){
                    continue; // On another PC
                }
                self::manager_run((string) $serverId, "thisIsNotAnAction");
                $states[$serverId] = self::$serverStats[$serverId]['state'] ?? "stopped";
                if(in_array($states[$serverId], ["online", "starting"], true) && is_array(self::$localServerStats[$serverId]['startSettings'] ?? null)){
                    $startSettings[$serverId] = self::$localServerStats[$serverId]['startSettings'];
                }
            }
            $checks = self::proxyChecks($id, $startSettings, $remote, is_array($extra['serverIps'] ?? null) ? $extra['serverIps'] : []);
            if($checks === false){
                return [
                    'success' => false,
                    'error' => "This isn't a Velocity proxy"
                ];
            }
            foreach($checks['servers'] as $serverId => &$server){
                $server['state'] = $states[$serverId] ?? "stopped";
                $server['job'] = self::backupJobSummary((string) $serverId);
            }
            unset($server);
            $result = [
                'success' => true,
                'checks' => $checks,
                'proxyState' => $serverStats['state']
            ];
            if(is_array($extra) && ($extra['forMain'] ?? false) === true){
                // The main PC checks the servers on other PCs against it, it doesn't pass it on to the website.
                $result['secret'] = self::proxySecret($id);
            }
            return $result;
        }
        elseif($action === "proxyContext"){
            // For the main PC, to fix a server on another PC that is behind this proxy.
            $routes = self::isProxy($id) ? self::proxyRoutes($id, self::proxyRemoteArg($extra)) : false;
            if($routes === false){
                return [
                    'success' => false,
                    'error' => "This isn't a Velocity proxy, or its velocity.toml couldn't be read"
                ];
            }
            return ['success' => true, 'routes' => $routes, 'secret' => self::proxySecret($id), 'port' => self::serverPort($id)];
        }
        elseif($action === "proxyServerChecks"){
            // This server is behind a proxy on another PC, see nodeProxy().
            $context = is_array($extra) ? $extra : [];
            $context['startSettings'] = in_array($serverStats['state'], ["online", "starting"], true) && is_array($localServerStats['startSettings'] ?? null) ? $localServerStats['startSettings'] : null;
            $server = self::proxyServerChecks($id, $context);
            if($server === false){
                return [
                    'success' => false,
                    'error' => "Unable to read server info"
                ];
            }
            if(is_bool($context['reached'] ?? null) && $serverStats['state'] === "online"){
                $server['checks'][] = [
                    'ok' => $context['reached'],
                    'level' => "error",
                    'text' => "The proxy's PC can connect to it on port " . self::serverPort($id) . ($context['reached'] ? "" : ", check this PC's firewall lets in connections to that port from the proxy's PC"),
                    'fix' => null
                ];
            }
            $server['state'] = $serverStats['state'];
            $server['job'] = self::backupJobSummary($id);
            return ['success' => true, 'server' => $server];
        }
        elseif($action === "proxyServerFix"){
            $fix = (is_array($extra) && is_string($extra['fix'] ?? null)) ? $extra['fix'] : "";
            $secret = (is_array($extra) && is_string($extra['secret'] ?? null)) ? $extra['secret'] : null;
            $serverIp = (is_array($extra) && is_string($extra['serverIp'] ?? null)) ? $extra['serverIp'] : "";
            $result = self::proxyServerFix($id, $fix, $secret, $serverIp);
            if($result['success']){
                $serverStats['newoutput'] .= self::manager_message(1, "Fixed " . $fix . " for a proxy on another PC", $id);
            }
            if($result['restart'] !== null && $serverStats['state'] === "stopped"){
                $result['restart'] = null;
            }
            return $result;
        }
        elseif($action === "proxySetServerIp"){
            // This server is behind a proxy on another PC, see nodeProxy().
            $serverIp = (is_array($extra) && is_string($extra['serverIp'] ?? null)) ? $extra['serverIp'] : "";
            $properties = self::parseServerPropertiesFile($id);
            if(!is_array($properties) || ($properties['server-ip'] ?? "") === $serverIp){
                // A server that hasn't made its server.properties yet listens on every address.
                return ['success' => true, 'changed' => false, 'running' => false];
            }
            if(!self::editServerPropertiesFile($id, ['server-ip' => $serverIp])){
                return [
                    'success' => false,
                    'error' => "Failed to change server-ip in server.properties"
                ];
            }
            $serverStats['newoutput'] .= self::manager_message(1, "server-ip set to " . ($serverIp === "" ? "blank" : $serverIp) . " for a proxy on another PC", $id);
            return ['success' => true, 'changed' => true, 'running' => $serverStats['state'] !== "stopped"];
        }
        elseif($action === "proxyFix"){
            $fix = (is_array($extra) && is_string($extra['fix'] ?? null)) ? $extra['fix'] : "";
            $serverId = (is_array($extra) && is_string($extra['server'] ?? null) && $extra['server'] !== "") ? $extra['server'] : null;
            $result = self::proxyFix($id, $fix, $serverId, self::proxyRemoteArg($extra), is_array($extra['serverIps'] ?? null) ? $extra['serverIps'] : []);
            if($result['success']){
                $serverStats['newoutput'] .= self::manager_message(1, "Fixed " . $fix . ($serverId === null ? "" : " for server " . $serverId), $id);
            }
            // A running proxy picks up new addresses without restarting.
            $result['reloaded'] = false;
            if($result['success'] && $fix === "proxyAddresses" && in_array($serverStats['state'], ["online", "starting"], true)){
                $result['reloaded'] = self::manager_sendCommandToServer($id, "velocity reload");
            }
            // A restart is only needed if it is running.
            if($result['restart'] !== null && (self::$serverStats[$result['restart']]['state'] ?? "stopped") === "stopped" && $result['restart'] !== $id){
                $result['restart'] = null;
            }
            if($result['restart'] === $id && $serverStats['state'] === "stopped"){
                $result['restart'] = null;
            }
            return $result;
        }
        elseif($action === "cancelBackup"){
            if(!isset(self::$backupJobs[$id])){
                return [
                    'success' => false,
                    'error' => "This server has no backup waiting"
                ];
            }
            $job = self::$backupJobs[$id];
            if(!in_array($job['phase'], ["waiting", "queued"], true)){
                return [
                    'success' => false,
                    'error' => match($job['kind'] ?? "backup"){"restore" => "The restore", "update" => "The update", "restart" => "The restart", default => "The backup"} . " has already started"
                ];
            }

            unset(self::$backupJobs[$id]);
            $what = match($job['kind'] ?? "backup"){"restart" => "The restart", "restore" => "Restoring backup " . $job['name'], "update" => "Updating to " . $job['name'], default => "Backup " . $job['name']};
            $serverStats['newoutput'] .= self::manager_message(1, $what . " cancelled", $id);
            if($serverStats['state'] === "online" && $job['firstWarningLeft'] !== null && self::canSay($id)){
                self::manager_sendCommandToServer($id, "say The " . match($job['kind'] ?? "backup"){"restore" => "restore", "update" => "update", default => "backup"} . " has been cancelled, the server is not restarting");
            }
            return [
                'success' => true
            ];
        }
        elseif($action === "backupStatus"){
            return [
                'success' => true,
                'job' => self::backupJobSummary($id),
                'lastResult' => self::$backupResults[$id] ?? null
            ];
        }
        elseif($action === "kill"){
            // proc_terminate only stops the process proc_open started, on Windows that is cmd.exe and Java would keep running,
            // so stop the whole process tree.
            if(is_resource($localServerStats['proc'])){
                if((is_int($processStats['pid']) && sysenv::killProcess($processStats['pid'], true)) || proc_terminate($localServerStats['proc'])){
                    return [
                        'success' => true
                    ];
                }
                else{
                    return [
                        'success' => false,
                        'error' => "Failed to send terminate command to minecraft server"
                    ];
                }
            }
            if(is_resource($localServerStats['backupProc'])){
                if((is_int($backupProcessStats['pid']) && sysenv::killProcess($backupProcessStats['pid'], true)) || proc_terminate($localServerStats['backupProc'])){
                    return [
                        'success' => true
                    ];
                }
                else{
                    return [
                        'success' => false,
                        'error' => "Failed to send terminate command to backup process"
                    ];
                }
            }
            return [
                'success' => false,
                'error' => "Nothing is running right now"
            ];
        }
        
        return [
            'success' => false,
            'error' => "Unknown action"
        ];
    }
    //Run by manager_run
    private static function manager_pings(string $id):void{
        self::$serverStats[$id]['lastPingCheck'] = time();

        self::manager_message(0, "Refreshing pings", $id);

        $serverPropertiesFile = self::$serverPropertiesCache[$id]['properties'];

        //Rcon ping
        self::$serverStats[$id]['lastRconPingResult'] = false;
        if(isset($serverPropertiesFile['enable-rcon']) && !(isset(self::$localServerStats[$id]['prerun']) && is_int(self::$localServerStats[$id]['prerun']))){
            if($serverPropertiesFile['enable-rcon'] === "true"){
                if(isset($serverPropertiesFile['rcon.port'])){
                    self::$serverStats[$id]['lastRconPingResult'] = network::ping("127.0.0.1", $serverPropertiesFile['rcon.port'], 0.100);
                }
            }
        }

        //MC ping
        self::$serverStats[$id]['lastPingResult'] = false;

        if(isset(self::$localServerStats[$id]['prerun']) && is_int(self::$localServerStats[$id]['prerun'])){
            self::$serverStats[$id]['lastPingResult'] = network::ping("127.0.0.1", self::$localServerStats[$id]['prerun'], 0.100);
        }
        elseif(isset($serverPropertiesFile['server-port'])){
            self::$serverStats[$id]['lastPingResult'] = network::ping("127.0.0.1", $serverPropertiesFile['server-port'], 0.100);
        }
        else{
            $port = "21" . $id;

            $customBind = self::specialSetting($id, "bind", "read");
            if(is_string($customBind)){
                $colon = strpos($customBind, ":");
                if($colon){
                    $port = substr($customBind, $colon +1);
                }
            }

            self::$serverStats[$id]['lastPingResult'] = network::ping("127.0.0.1", $port, 0.100);
        }
    }
    /**
     * Reads the lines added to a server's log into its console, apart from the answers to mcservers' own list commands (see manager_queryPlayers()).
     */
    private static function manager_readConsoleLog(string $id, string $serverDir):void{
        $logFile = self::joinPath($serverDir, "logs", "latest.log");
        if(!is_file($logFile)){
            // A log that appears later, such as on a new server's first start, is read from its first line.
            self::manager_readNewLogLines($logFile, true);
            return;
        }
        $lines = self::manager_takePlayerLines($id, self::manager_readNewLogLines($logFile));
        if($lines !== []){
            self::$serverStats[$id]['newoutput'] .= implode("\n", $lines) . "\n";
        }
    }
    /**
     * A console line's message without the time, thread and logger in front of it, and without colours.
     * Vanilla: "[12:00:00] [Server thread/INFO]: msg", Forge: "[16Dec2026 12:00:00.000] [Server thread/INFO] [minecraft/DedicatedServer]: msg",
     * Paper and Velocity: "[12:00:00 INFO]: msg". A line with none of that (the rest of a message with more than one line) is given as it is.
     */
    private static function consoleMessage(string $line):string{
        $line = preg_replace('/\x1b\[[0-9;]*[A-Za-z]|\x{00A7}[0-9A-FK-ORXa-fk-orx]/u', "", $line) ?? $line;
        $line = rtrim($line, "\r\n");
        return preg_match('/^\[[^\]]*\](?: \[[^\]]*\])*: (.*)$/s', $line, $match) === 1 ? $match[1] : $line;
    }
    /**
     * Takes the answer to a list command mcservers sent out of a server's new console lines, and keeps who is online from it.
     * Only while an answer is expected, so lines like it at other times (someone typing "list" in the console) are still shown.
     *
     * @return array The lines left for the console.
     */
    private static function manager_takePlayerLines(string $id, array $lines):array{
        $query = &self::$playerQueries[$id];
        if(!is_array($query)){
            $query = ['pending' => null, 'result' => null, 'skipBlankUntil' => 0.0];
        }
        $now = microtime(true);
        if(is_array($query['pending']) && $now - $query['pending']['sent'] > 10){
            $query['pending'] = null;
        }
        if($query['pending'] === null && $query['skipBlankUntil'] < $now){
            return $lines;
        }

        $left = [];
        foreach($lines as $line){
            $message = self::consoleMessage((string) $line);
            $pending = &$query['pending'];
            // Some mods and plugins log the answer with a label in front, e.g. "System chat: There are 1 of a max of 20 players online: Tom".
            // Only a short plain label, never player chat ("<Tom> There are..."), and the same label on an old server's line of names.
            $label = "";
            if(preg_match('/^([A-Za-z][A-Za-z0-9 _-]{0,39}): (?=There (?:are|is) |\[[^\]]+\] \(\d+\)|\d+ players? (?:is|are) currently|Total players online)/', $message, $match) === 1){
                $label = $match[0];
                $message = substr($message, strlen($label));
            }
            elseif(is_array($pending) && $pending['awaitNames'] && $pending['label'] !== "" && str_starts_with($message, $pending['label'])){
                $message = substr($message, strlen($pending['label']));
            }
            if($pending === null){
                // The empty second line of an old server's answer when nobody is online.
                if($query['skipBlankUntil'] >= $now && trim($message) === ""){
                    $query['skipBlankUntil'] = 0.0;
                    continue;
                }
                $left[] = $line;
                continue;
            }
            $done = false;
            if($pending['kind'] === "list"){
                if($pending['awaitNames']){
                    // Old servers (1.12 and older, and Bukkit's list) put the names on the line after the count.
                    $pending['players'] = self::parsePlayerNames($message);
                    $done = true;
                }
                elseif(preg_match('/^There (?:are|is) (\d+) (?:of a max of|out of maximum) (\d+) players? online\.?:?\s?(.*)$/', $message, $match) === 1){
                    $pending['online'] = (int) $match[1];
                    $pending['max'] = (int) $match[2];
                    $pending['players'] = self::parsePlayerNames($match[3]);
                    $done = true;
                }
                elseif(preg_match('/^There (?:are|is) (\d+)\/(\d+) players? online:?\s*$/', $message, $match) === 1){
                    $pending['online'] = (int) $match[1];
                    $pending['max'] = (int) $match[2];
                    if($pending['online'] === 0){
                        $query['skipBlankUntil'] = $now + 3;
                        $done = true;
                    }
                    else{
                        $pending['awaitNames'] = true;
                        $pending['label'] = $label;
                    }
                }
                else{
                    $left[] = $line;
                    continue;
                }
            }
            else{
                // Velocity's "glist all" and BungeeCord/Waterfall's "glist all": a line for each server, then the total.
                if(preg_match('/^\[([^\]]+)\] \((\d+)\): ?(.*)$/', $message, $match) === 1){
                    $pending['servers'][] = $match[1];
                    foreach(self::parsePlayerNames($match[3]) as $player){
                        $player['server'] = $match[1];
                        $pending['players'][] = $player;
                    }
                }
                elseif(preg_match('/^(\d+) players? (?:is|are) currently connected to the proxy\.?$/', $message, $match) === 1
                    || preg_match('/^Total players online: (\d+)$/', $message, $match) === 1){
                    $pending['online'] = (int) $match[1];
                    $done = true;
                }
                else{
                    $left[] = $line;
                    continue;
                }
            }
            if($done){
                $query['result'] = [
                    'time' => $now,
                    'online' => $pending['online'] ?? count($pending['players']),
                    'max' => $pending['max'],
                    'players' => $pending['players'],
                    'servers' => $pending['servers']
                ];
                $query['pending'] = null;
            }
            unset($pending);
        }
        return $left;
    }
    /**
     * The players in a list command's answer: "Tom, Bob" or, from "list uuids", "Tom (069a79f4-44e9-4726-a5be-fca90e38aaf5), Bob (...)".
     *
     * @return array A list of ['name', 'uuid' (null if not given)].
     */
    private static function parsePlayerNames(string $text):array{
        $players = [];
        foreach(explode(",", $text) as $part){
            $part = trim($part);
            if($part === ""){
                continue;
            }
            $uuid = null;
            if(preg_match('/^(.*?)\s*\(([0-9a-fA-F-]{32,36})\)$/', $part, $match) === 1){
                $part = $match[1];
                $uuid = self::normalUuid($match[2]);
            }
            $players[] = ['name' => $part, 'uuid' => $uuid, 'server' => null];
        }
        return $players;
    }
    /**
     * Asks a running server who is online with its own list command ("list uuids", or "glist all" on a proxy), and reads the answer from its log.
     * Waits up to 2 seconds for it, an answer from the last 2 seconds is used again (the page asking every few seconds in two browser tabs).
     *
     * @return array|string The result (see manager_takePlayerLines()), or why there isn't one.
     */
    private static function manager_queryPlayers(string $id, string $serverDir, bool $isProxy):array|string{
        $query = &self::$playerQueries[$id];
        if(!is_array($query)){
            $query = ['pending' => null, 'result' => null, 'skipBlankUntil' => 0.0];
        }
        $now = microtime(true);
        if($query['pending'] === null && is_array($query['result']) && $now - $query['result']['time'] < 2){
            return $query['result'];
        }
        // The lines so far go to the console first, so an old answer isn't taken for the new one.
        self::manager_readConsoleLog($id, $serverDir);
        if($query['pending'] === null || $now - $query['pending']['sent'] > 5){
            $command = $isProxy ? "glist all" : "list uuids";
            if(!self::manager_sendCommandToServer($id, $command)){
                return "The server's console couldn't be written to";
            }
            $query['pending'] = ['sent' => $now, 'kind' => $isProxy ? "glist" : "list", 'awaitNames' => false, 'label' => "", 'online' => null, 'max' => null, 'players' => [], 'servers' => []];
        }
        $sent = $query['pending']['sent'];
        $until = microtime(true) + 2;
        while(microtime(true) < $until){
            usleep(50000);
            self::manager_readConsoleLog($id, $serverDir);
            if(is_array($query['result']) && $query['result']['time'] >= $sent){
                return $query['result'];
            }
        }
        return "The server didn't answer its list command in time";
    }
    /**
     * Whether a name can be put in a console command: a player name (Bedrock players through Floodgate start with a . or *) or a proxy's server name.
     */
    private static function commandSafeName(string $name, int $max):bool{
        return preg_match('/^[A-Za-z0-9_.*\-]{1,' . $max . '}$/', $name) === 1;
    }
    private static function manager_sendCommandToServer(string $id, string $command):bool{
        if(empty($command) || !self::validateId($id, true) || !isset(self::$localServerStats[$id])){
            return false;
        }

        if(!isset(self::$localServerStats[$id]['pipes'][0]) || !is_resource(self::$localServerStats[$id]['pipes'][0])){
            return false;
        }

        return (bool) fwrite(self::$localServerStats[$id]['pipes'][0], $command . "\n");
    }
    private static function manager_message(int $type, string $text, string $id):string{
        $type = min(max($type, 0), 3);
        $string = '[' . date("H:i:s") . '] [MCSM ' . $id . '/' . ["Verbose","Info","Warning","Error"][$type] . ']: ' . $text . "\n";
        if($type){
            echo cli_formatter::formatLine($string, ["green","yellow","red"][$type-1], false, false);
        }
        elseif(verboseLogging()){
            echo $string;
        }

        if(settings::read("logServerMessages")){
            ob_start();
            mklog(min($type, 2), "ManagerMessage: " . $text);
            ob_end_clean();
        }

        return $string;
    }
    /**
     * Gets the lines added to a server's log file since the last call, the first call only starts following it.
     * The file is opened for each read rather than kept open, so it never stops Minecraft moving the old log away when the server starts again.
     * A new log is recognised by its first line being different, or it being shorter than what was already read,
     * so it is still noticed when the new log has already grown past the old one's length by the time it is next read.
     */
    private static function manager_readNewLogLines(string $file, bool $missing=false, bool $skip=false):array{
        static $tracked = [];

        if($skip){
            // Carries on from the end of the log as it is now, such as one a restore has put back, so its old lines aren't shown again.
            $fp = @fopen($file, "rb");
            if($fp){
                $tracked[$file] = ['pos' => fstat($fp)['size'], 'head' => self::logFileHead($fp)];
                fclose($fp);
            }
            else{
                unset($tracked[$file]);
            }
            return [];
        }
        if($missing){
            if(!isset($tracked[$file])){
                $tracked[$file] = ['pos' => 0, 'head' => ''];
            }
            return [];
        }

        $fp = @fopen($file, "rb");
        if(!$fp){
            // While a server starts again, the old log has been moved away and the new one might not be there yet.
            return isset($tracked[$file]) ? [] : ["[Unable to open $file]"];
        }

        $head = self::logFileHead($fp);
        $size = fstat($fp)['size'];

        if(!isset($tracked[$file])){
            $tracked[$file] = ['pos' => $size, 'head' => $head];
            fclose($fp);
            return []; // start at the end, nothing to return on the first call
        }

        $pos = $tracked[$file]['pos'];
        $knownHead = $tracked[$file]['head'];

        // A different log file, or this one was emptied and started again.
        if($size < $pos || ($knownHead !== '' && $head !== $knownHead)){
            $pos = 0;
        }

        fseek($fp, $pos);

        $newLines = [];
        while(($line = fgets($fp)) !== false){
            // A line Minecraft is still writing is left for the next call, rather than being shown in two pieces.
            if(!str_ends_with($line, "\n")){
                break;
            }
            $pos = ftell($fp);

            $line = rtrim($line, "\r\n");
            if(!self::isOwnRconConnectionLine($line)){
                $newLines[] = $line;
            }
        }
        fclose($fp);

        $tracked[$file] = ['pos' => $pos, 'head' => $head];
        return $newLines;
    }
    /**
     * The first line of an open log file, which identifies it as every Minecraft log starts with the time it was started.
     * Empty until the first line has been written in full.
     */
    private static function logFileHead($fp):string{
        rewind($fp);
        $start = (string) fread($fp, 1024);
        $newline = strpos($start, "\n");
        return $newline === false ? '' : substr($start, 0, $newline + 1);
    }
    /**
     * Whether a log line is Minecraft logging an RCON connection from this computer, which mcservers makes about once a minute
     * to check the server is still responding. RCON connections from anywhere else are still shown.
     * Vanilla, Forge and Paper all log "Thread RCON Client /<address> started" and "... shutting down".
     */
    private static function isOwnRconConnectionLine(string $line):bool{
        return preg_match('#Thread RCON Client /(127\.\d+\.\d+\.\d+|0:0:0:0:0:0:0:1|::1|localhost)\S* (started|shutting down)\s*$#', $line) === 1;
    }
    /**
     * Builds the command that starts a server.
     *
     * @return string|null The command, or null if the Java the server needs is not installed.
     */
    private static function manager_makeRunCommand(array $serverInfo, string $serverDir):?string{
        $run = &$serverInfo['run'];
        $versions = &$serverInfo['version'];

        if($run['customArgsOverwriteRun']){
            return self::tagServerInfo($run['customArgs'], $versions, $serverDir);
        }

        $java = self::javaExecutable($serverInfo, false);
        if($java === null){
            return null;
        }

        // exec: on Linux the shell proc_open runs the command in becomes Java, so the process mcservers holds is Java itself.
        $command = (PHP_OS_FAMILY === 'Windows' ? "" : "exec ") . cmd::arg($java) . " ";

        if($run['maxMem'] > 0){
            $command .= "-Xmx" . $run['maxMem'] . "M ";
        }
        if($run['minMem'] > 0){
            $command .= "-Xms" . $run['minMem'] . "M ";
        }

        $customArgs = trim(self::tagServerInfo($run['customArgs'], $versions, $serverDir));
        if($customArgs !== ""){
            $command .= $customArgs . " ";
        }

        if(is_string($run['jarFile']) && !empty($run['jarFile'])){
            $command .= "-jar " . cmd::arg(self::tagServerInfo($run['jarFile'], $versions, $serverDir)) . " ";
        }

        if($run['hideGui']){
            $command .= "nogui ";
        }

        return substr($command, 0, -1);
    }

    //run by client through communicator
    public static function manager_getServerStates(bool $checkSettings=false):array|false{
        $allServers = self::allServers();
        if(!is_array($allServers)){
            return false;
        }

        $states = [];
        // Servers being made in the background (see queueCreate()), so they are listed and their ids aren't given out again.
        foreach(self::creatingServers() as $creatingId => $creating){
            $states[$creatingId] = ['state' => "installing", 'creating' => true];
            if($checkSettings){
                $states[$creatingId] += [
                    'name' => (string) ($creating['serverData']['name'] ?? "Server " . $creatingId),
                    'type' => (string) ($creating['version']['type'] ?? ""),
                    'version' => (string) ($creating['version']['version'] ?? "")
                ];
            }
        }
        foreach($allServers as $server){
            $states[$server]['state'] = (isset(self::$serverStats[$server]) ? self::$serverStats[$server]['state'] : "stopped");

            if($checkSettings){
                $info = self::serverInfo($server);
                if(!is_array($info)){
                    continue;
                }

                if(isset($info['name']) && is_string($info['name'])){
                    $states[$server]['name'] = $info['name'];
                }
                if(isset($info['version']['type']) && is_string($info['version']['type'])){
                    $states[$server]['type'] = $info['version']['type'];
                }
                if(isset($info['version']['version']) && is_string($info['version']['version'])){
                    $states[$server]['version'] = $info['version']['version'];
                }
                if(isset($info['run']['maxMem']) && is_int($info['run']['maxMem'])){
                    $states[$server]['memory'] = $info['run']['maxMem'];
                }
            }
        }

        return $states;
    }

    //Nodes
    /*
     * Other PCs (nodes) can run their own servers: each runs PHP-CLI with mcservers and communicator_server, and is fully in charge of its own servers.
     * The main PC, the one the website talks to, has a list of the nodes and a map of which server id is on which node.
     * Communicator actions (see communicatorServerActions) go through nodeCall(), which runs them here or forwards them to the node that has the server.
     * A node is an ordinary mcservers install, it doesn't know it is one.
     */
    private static $nodeStatus = [];
    private static $forMainPc = false; // Running an action the main PC sent, see nodeLocal()

    /**
     * How each communicator action is handled when there are nodes: [the local function, route].
     * Routes: "id" (the first argument is a server id: run where that server is), "merge" (run on every PC and combine the results), "local" (only on the main PC).
     */
    private const NODE_ROUTES = [
        'manage' => ['manager_run', 'id'],
        'getManagerStates' => ['manager_getServerStates', 'merge'],
        'listVersions' => ['listVersions', 'local'],
        'listSpecialVersions' => ['listSpecialVersions', 'local'],
        'listChannels' => ['listChannels', 'local'],
        'whitelists' => ['whitelists', 'merge'],
        'commonSettings' => ['commonSettings', 'id'],
        'memoryOverview' => ['memoryOverview', 'merge'],
        'backupOverview' => ['backupOverview', 'id'],
        'setAutoBackupSettings' => ['setAutoBackupSettings', 'id'],
        'deleteBackup' => ['deleteBackup', 'id'],
        'setBackupStorage' => ['setBackupStorage', 'id'],
        'lookupPlayer' => ['lookupPlayer', 'local'],
        'serverInfo' => ['serverInfo', 'id'],
        'serverDir' => ['serverDir', 'id'],
        'deleteServer' => ['deleteServer', 'id'],
        'deleteServerResult' => ['deleteServerResult', 'id'],
        'createServer' => ['createServer', 'local'],
        'queueCreate' => ['queueCreate', 'local'],
        'creationStatus' => ['creationStatus', 'id'],
        'recommendedSpecialVersion' => ['recommendedSpecialVersion', 'local'],
        // For deleted servers, see listRetiredServers().
        'retiredBackupInfo' => ['retiredBackupInfo', 'local'],
        'deleteAllBackups' => ['deleteAllBackups', 'local'],
        'forgetServerMemory' => ['forgetServerMemory', 'local'],
        'updateServer' => ['updateServer', 'id'],
        'whatIsTheStartCommand' => ['whatIsTheStartCommand', 'id'],
        'serverPropertiesFileInfo' => ['serverPropertiesFileInfo', 'local'],
        'parseServerPropertiesFile' => ['parseServerPropertiesFile', 'id'],
        'writeServerPropertiesFile' => ['writeServerPropertiesFile', 'id'],
        'editServerPropertiesFile' => ['editServerPropertiesFile', 'id'],
        'listContents' => ['listContents', 'id'],
        'contentUpdates' => ['contentUpdates', 'id'],
        'updateContent' => ['updateContent', 'id'],
        'linkContent' => ['linkContent', 'id'],
        'unlinkContent' => ['unlinkContent', 'id'],
        'deleteContent' => ['deleteContent', 'id'],
        'addModrinthContentToServer' => ['addModrinthContentToServer', 'id'],
        // Only ever run on the PC asked, used by the main PC to talk to nodes.
        'nodeHello' => ['nodeHello', 'local'],
        'nodeFiles' => ['nodeFilesLocal', 'local'],
        'proxyBackends' => ['proxyBackends', 'local'],
        'onlineOnlyInfo' => ['onlineOnlyInfo', 'local'],
        // The steps of moving a server, run on the PC it is moving from or to, see moveWorker().
        'moveLock' => ['moveLock', 'local'],
        'moveUnlock' => ['moveUnlock', 'local'],
        'moveList' => ['moveList', 'local'],
        'moveRead' => ['moveRead', 'local'],
        'moveDetach' => ['moveDetach', 'local'],
        'moveReattach' => ['moveReattach', 'local'],
        'moveCleanup' => ['moveCleanup', 'local'],
        'moveBegin' => ['moveBegin', 'local'],
        'moveWrite' => ['moveWrite', 'local'],
        'moveAttach' => ['moveAttach', 'local'],
        'moveAbort' => ['moveAbort', 'local'],
    ];
    // Manager actions of proxies, which the main PC coordinates when the proxy and its servers can be on different PCs, see nodeProxy().
    private const NODE_PROXY_ACTIONS = ['proxyRoutes', 'proxySaveRoutes', 'proxyChecks', 'proxyFix'];
    // Actions that can take a long time on a node, such as downloading a server.
    private const NODE_SLOW_ACTIONS = ['createServer', 'updateServer', 'deleteServer', 'deleteServerResult', 'addModrinthContentToServer', 'contentUpdates', 'updateContent', 'linkContent', 'deleteContent'];

    /**
     * Runs a communicator action here or on the node that has the server. See NODE_ROUTES.
     * @internal Called by communicator_server for the actions in communicatorServerActions().
     */
    public static function nodeCall(string $action, mixed ...$args):mixed{
        $route = self::NODE_ROUTES[$action] ?? null;
        if($route === null){
            mklog(2, "Unknown action " . $action);
            return false;
        }
        [$function, $mode] = $route;

        if($mode === "local" || ($mode === "id" && self::nodes() === [])){
            return self::nodeRunLocal($function, $args);
        }

        if($mode === "id"){
            // A server being moved can be looked at, not changed.
            $moving = self::moveBusyJobs()[(string) ($args[0] ?? "")] ?? null;
            if($moving !== null && !self::moveAllowedWhileMoving($action, $args)){
                $error = "Server " . $moving['id'] . " is being moved to " . self::pcLabel($moving['to']) . ", it can be changed again once it has moved";
                return $action === "manage" ? ['success' => false, 'error' => $error] : false;
            }
            if($action === "manage" && in_array($args[1] ?? null, self::NODE_PROXY_ACTIONS, true)){
                return self::nodeProxy((string) ($args[0] ?? ""), (string) $args[1], $args[2] ?? null);
            }
            // A node's server whose backups are in this PC's OneDrive folder, reached over the network: this PC does the OneDrive things.
            if($action === "setBackupStorage" && self::managedOneDriveFolder() !== null){
                $folder = self::backupsFolder((string) ($args[0] ?? ""));
                if($folder !== null && is_string($args[1] ?? null) && self::backupArchive($folder, $args[1]) !== null){
                    return self::setBackupStorage((string) $args[0], $args[1], (string) ($args[2] ?? ""));
                }
            }
            $result = self::nodeCallById($action, $args);
            if($action === "backupOverview" && is_array($result) && ($result['oneDrive'] ?? null) === null && self::serverNode((string) $args[0]) !== null && self::mainDoesOneDriveFor($result['backupsMarker'] ?? null)){
                $storage = self::backupStorage((string) $args[0]);
                foreach($result['backups'] as $i => $backup){
                    $result['backups'][$i]['storage'] = $storage[$backup['name']] ?? null;
                }
                $result['oneDrive'] = self::managedOneDriveFolder();
                $result['oneDriveBy'] = "the main PC";
            }
            if($moving !== null && $action === "manage" && ($args[1] ?? null) === "getStats" && is_array($result['stats'] ?? null)){
                $result['stats']['state'] = "moving";
            }
            // Proxies on other PCs are given a server's new port, as its own PC only knows about its own proxies.
            if($action === "manage" && ($args[1] ?? null) === "setSettings" && is_array($result) && !empty($result['success']) && in_array("port", $result['changed'] ?? [], true)){
                $result['proxies'] = array_values(array_unique(array_merge($result['proxies'] ?? [], self::nodeProxyPortChanged((string) $args[0]))));
            }
            return $result;
        }

        return self::nodeMerge($action, $function, $args);
    }
    /**
     * Runs an "id" action where the server is, see NODE_ROUTES.
     */
    private static function nodeCallById(string $action, array $args):mixed{
        $function = self::NODE_ROUTES[$action][0];
        $id = (string) ($args[0] ?? "");
        $nodeName = self::validateId($id, true) ? self::serverNode($id) : null;
        if($nodeName === null){
            return self::nodeRunLocal($function, $args);
        }
        $known = self::nodeServerMap()[$id] ?? [];
        if($action === "deleteServer" || $action === "deleteServerResult"){
            // What it was, for the list of deleted servers.
            $info = self::nodeForward($nodeName, "serverInfo", [$id]);
            if($info['success'] && is_array($info['result'])){
                $known = ['name' => $info['result']['name'] ?? "", 'type' => $info['result']['version']['type'] ?? "", 'version' => $info['result']['version']['version'] ?? ""];
            }
        }
        $result = self::nodeForward($nodeName, $action, $args);
        if($result['success']){
            if(($action === "deleteServer" && $result['result'] === true) || ($action === "deleteServerResult" && ($result['result']['success'] ?? false) === true)){
                self::nodeForgetServer($id);
                self::retireId($id, $known, $nodeName);
            }
            return $result['result'];
        }
        // The website shows manager errors, other actions just fail.
        return $action === "manage" ? ['success' => false, 'error' => $result['error']] : false;
    }
    /**
     * Runs an action's local function, with what the main PC sent. Nodes get every forwarded action through this.
     * @internal Called by communicator_server for the nodeLocal action.
     */
    public static function nodeLocal(string $action, array $args):mixed{
        $route = self::NODE_ROUTES[$action] ?? null;
        if($route === null){
            mklog(2, "The main PC asked for an unknown action: " . $action);
            return false;
        }
        self::$forMainPc = true;
        try{
            return self::nodeRunLocal($route[0], array_values($args));
        }
        finally{
            self::$forMainPc = false;
        }
    }
    private static function nodeRunLocal(string $function, array $args):mixed{
        if($function === "manager_run"){
            // manager_run only accepts calls from communicator_server, which this is, one step removed.
            self::$bypassCommunicatorRunRequrement = true;
            try{
                return self::manager_run(...$args);
            }
            finally{
                self::$bypassCommunicatorRunRequrement = false;
            }
        }
        return self::$function(...$args);
    }

    /**
     * The nodes this PC sends actions to: name => ['address', 'port', 'password' (base64, as the communicator stores it)].
     */
    public static function nodes():array{
        $nodes = settings::read('nodes');
        return is_array($nodes) ? $nodes : [];
    }
    /**
     * Which node a server is on, or null if it is on this PC (or unknown).
     */
    public static function serverNode(string $id):?string{
        $serversDir = self::serverDir();
        if(is_string($serversDir) && is_file(self::joinPath($serversDir, $id, "mcserversInfo.json"))){
            return null;
        }
        $map = self::nodeServerMap();
        $nodeName = $map[$id]['node'] ?? null;
        return is_string($nodeName) && isset(self::nodes()[$nodeName]) ? $nodeName : null;
    }
    /**
     * The servers known to be on nodes: id => ['node', 'name', 'type', 'version', 'memory'], as last seen.
     * It is kept so servers on a node that can't be reached are still shown, and their ids aren't given out again.
     */
    private static function nodeServerMap():array{
        $map = settings::read('nodeServers');
        return is_array($map) ? $map : [];
    }
    private static function nodeSaveServerMap(array $map):void{
        ksort($map);
        if($map !== self::nodeServerMap() && !settings::set('nodeServers', $map, true)){
            mklog(2, "Failed to save which servers are on which PC");
        }
    }
    private static function nodeForgetServer(string $id):void{
        $map = self::nodeServerMap();
        unset($map[$id]);
        self::nodeSaveServerMap($map);
    }

    /**
     * Sends an action to a node.
     *
     * @return array ['success' => bool, 'result' => what the action returned, 'error' => why it failed].
     */
    private static function nodeForward(string $nodeName, string $action, array $args, ?array $node=null):array{
        $node = $node ?? (self::nodes()[$nodeName] ?? null);
        if(!is_array($node)){
            return ['success' => false, 'result' => null, 'error' => "There is no PC called " . $nodeName];
        }
        // A PC that couldn't be reached isn't tried again for a while, so pages don't wait on it every time.
        $status = self::$nodeStatus[$nodeName] ?? null;
        if(is_array($status) && !$status['up'] && microtime(true) - $status['checked'] < 15){
            return ['success' => false, 'result' => null, 'error' => $nodeName . " couldn't be reached: " . $status['error']];
        }

        $timeout = in_array($action, self::NODE_SLOW_ACTIONS, true) ? 900 : 60;
        $response = self::nodeRequest($node, [
            'type' => "custom",
            'payload' => ['package' => "mcservers", 'action' => "nodeLocal", 'args' => [$action, array_values($args)]]
        ], $timeout);

        if($response === null || !is_array($response) || !isset($response['success'])){
            $error = is_string($response) ? $response : "No answer";
            self::$nodeStatus[$nodeName] = ['up' => false, 'checked' => microtime(true), 'error' => $error];
            mklog(2, "PC " . $nodeName . " couldn't be reached: " . $error);
            return ['success' => false, 'result' => null, 'error' => $nodeName . " couldn't be reached: " . $error];
        }
        self::$nodeStatus[$nodeName] = ['up' => true, 'checked' => microtime(true), 'error' => ""];
        if(!$response['success']){
            $error = (string) ($response['error'] ?? "unknown error");
            if(str_contains($error, "nodeLocal")){
                $error = "it needs mcservers 1.31.0 or newer";
            }
            return ['success' => false, 'result' => null, 'error' => $nodeName . ": " . $error];
        }
        return ['success' => true, 'result' => $response['result'] ?? null, 'error' => ""];
    }
    /**
     * Sends a communicator request with a node's own password, the same way communicator_client does with this PC's password.
     *
     * @return array|string|null The node's response, or an error message.
     */
    private static function nodeRequest(array $node, array $data, int $timeout):array|string|null{
        if(!class_exists('communicator') || !function_exists('socket_create')){
            return "the communicator package or sockets extension isn't loaded";
        }
        $address = (string) ($node['address'] ?? "");
        $ip = filter_var($address, FILTER_VALIDATE_IP) ? $address : gethostbyname($address);
        if(!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)){
            return "its address " . $address . " couldn't be found";
        }
        $socketError = "";
        $socket = communicator::connect($ip, (int) ($node['port'] ?? 8080), 3, $socketError);
        if($socket === null){
            return $socketError !== "" ? $socketError : "couldn't connect";
        }
        // Without these a node that stops answering part way through would hold this PC up for ever.
        socket_set_option($socket, SOL_SOCKET, SO_RCVTIMEO, ['sec' => $timeout, 'usec' => 0]);
        socket_set_option($socket, SOL_SOCKET, SO_SNDTIMEO, ['sec' => 30, 'usec' => 0]);

        $data['version'] = 4;
        $message = json_encode([
            'name' => communicator::getName(),
            'password' => (string) ($node['password'] ?? ""),
            'time' => time(),
            'data' => $data
        ]);
        if(!is_string($message)){
            communicator::close($socket);
            return "the request couldn't be encoded";
        }
        if(!self::socketSend($socket, base64_encode($message))){
            communicator::close($socket);
            return "the request couldn't be sent";
        }
        $reply = communicator::receive($socket);
        communicator::close($socket);
        if(!is_string($reply) || $reply === ""){
            return "no answer, check its communicator password and that this PC's name isn't blocked there";
        }

        $reply = json_decode((string) base64_decode($reply, true), true);
        if(!is_array($reply) || !isset($reply['data'])){
            return "an unreadable answer";
        }
        // The node answers with its own password, which shows it is the PC it should be.
        if(($reply['password'] ?? null) !== ($node['password'] ?? "")){
            return "it answered with a different password";
        }
        return is_array($reply['data']) ? $reply['data'] : "an unreadable answer";
    }

    /**
     * Sends a message the way communicator::send does, without copying the rest of the message for every part sent, which is slow for large messages.
     */
    private static function socketSend(Socket $socket, string $data):bool{
        $length = strlen($data);
        if(!socket_write($socket, (string) $length, 20) || socket_read($socket, 2, PHP_BINARY_READ) !== "OK"){
            return false;
        }
        for($sent = 0; $sent < $length; ){
            $written = socket_write($socket, substr($data, $sent, 65536));
            if(!$written){
                return false;
            }
            $sent += $written;
        }
        return socket_read($socket, 2, PHP_BINARY_READ) === "OK";
    }
    /**
     * Runs a "merge" action on this PC and every node, combining the results.
     */
    private static function nodeMerge(string $action, string $function, array $args):mixed{
        $local = self::nodeRunLocal($function, $args);
        $nodes = self::nodes();

        if($action === "memoryOverview"){
            $all = [array_merge(['node' => "", 'label' => "This PC (" . (class_exists('communicator') ? communicator::getName() : "main") . ")", 'reachable' => true], is_array($local) ? $local : [])];
            foreach($nodes as $nodeName => $node){
                $result = self::nodeForward((string) $nodeName, $action, $args);
                $all[] = array_merge(['node' => (string) $nodeName, 'label' => (string) $nodeName, 'reachable' => $result['success'], 'error' => $result['error']], is_array($result['result']) ? $result['result'] : []);
            }
            return ['nodes' => $all];
        }

        // getManagerStates and whitelists: id => info, from every PC.
        $merged = [];
        foreach(is_array($local) ? $local : [] as $id => $info){
            $merged[(string) $id] = (is_array($info) ? $info : []) + ['node' => ""];
        }
        $map = self::nodeServerMap();
        foreach($nodes as $nodeName => $node){
            $nodeName = (string) $nodeName;
            $result = self::nodeForward($nodeName, $action, $args);
            if(!$result['success'] || !is_array($result['result'])){
                if($action === "getManagerStates"){
                    // Servers on a PC that can't be reached are still listed, as they were last seen.
                    foreach($map as $id => $known){
                        if(($known['node'] ?? null) === $nodeName && !isset($merged[$id])){
                            $merged[$id] = array_intersect_key($known, array_flip(['name', 'type', 'version', 'memory'])) + ['state' => "unreachable", 'node' => $nodeName];
                        }
                    }
                }
                continue;
            }
            $seen = [];
            foreach($result['result'] as $id => $info){
                $id = (string) $id;
                if(isset($merged[$id])){
                    mklog(2, "Server " . $id . " is on both " . ($merged[$id]['node'] === "" ? "this PC" : $merged[$id]['node']) . " and " . $nodeName . ", the one on " . $nodeName . " is hidden until one of them is changed");
                    continue;
                }
                $merged[$id] = (is_array($info) ? $info : []) + ['node' => $nodeName];
                $seen[] = $id;
            }
            if($action === "getManagerStates"){
                // The map follows what the node has: servers made there by hand appear, deleted ones go.
                foreach($map as $id => $known){
                    if(($known['node'] ?? null) === $nodeName && !in_array((string) $id, $seen, true)){
                        unset($map[$id]);
                    }
                }
                foreach($seen as $id){
                    $known = $map[$id] ?? [];
                    $known['node'] = $nodeName;
                    foreach(['name', 'type', 'version', 'memory'] as $key){
                        if(isset($merged[$id][$key])){
                            $known[$key] = $merged[$id][$key];
                        }
                    }
                    $map[$id] = $known;
                }
            }
        }
        if($action === "getManagerStates"){
            // Servers of PCs that were removed aren't kept.
            $map = array_filter($map, fn($known) => isset($nodes[$known['node'] ?? ""]));
            self::nodeSaveServerMap($map);

            // Servers being moved, including the moment one is on neither PC.
            foreach(self::moveBusyJobs() as $id => $job){
                $merged[$id] = ['state' => "moving", 'node' => $merged[$id]['node'] ?? $job['from'], 'move' => self::moveJobSummary($job)] + ($merged[$id] ?? ['name' => $job['name']]);
            }
        }
        ksort($merged);
        return $merged;
    }

    /**
     * Every PC's servers as proxies need them: PC ("" for this one) => proxyBackends(), or null for a PC that can't be reached.
     */
    private static function nodeProxyBackends():array{
        $all = ["" => self::proxyBackends()];
        foreach(self::nodes() as $nodeName => $node){
            $result = self::nodeForward((string) $nodeName, "proxyBackends", []);
            $all[(string) $nodeName] = $result['success'] && is_array($result['result']) ? $result['result'] : null;
        }
        return $all;
    }
    /**
     * The address a proxy on one PC connects to another PC with ("" is this PC), or null if it isn't known.
     * Nodes are reached at the address they were added with. This PC's address is the one it has on the network it reaches the proxy's PC through.
     */
    private static function nodeHostFor(string $serverPc, string $proxyPc):?string{
        if($serverPc === $proxyPc){
            return "127.0.0.1";
        }
        if($serverPc !== ""){
            $address = (string) (self::nodes()[$serverPc]['address'] ?? "");
            return $address === "" ? null : $address;
        }
        return self::localAddressToward((string) (self::nodes()[$proxyPc]['address'] ?? ""));
    }
    /**
     * This PC's own address on the network an address is reached through, such as 192.168.1.10 when it is 192.168.1.20, or null if it can't be found.
     */
    public static function localAddressToward(string $address):?string{
        $ip = filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? $address : gethostbyname($address);
        if(!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) || !function_exists('socket_create')){
            return null;
        }
        if(str_starts_with($ip, "127.")){
            return "127.0.0.1";
        }
        $socket = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
        if($socket === false){
            return null;
        }
        // Connecting a UDP socket doesn't send anything, it only picks the network the address is reached through.
        $local = null;
        $found = @socket_connect($socket, $ip, 9) && @socket_getsockname($socket, $local);
        socket_close($socket);
        return $found && is_string($local) && filter_var($local, FILTER_VALIDATE_IP) && $local !== "0.0.0.0" ? $local : null;
    }
    /**
     * Where everything is, for a proxy action.
     *
     * @return array ['pcs' => nodeProxyBackends(), 'proxyPc' => the proxy's PC, 'pcOf' => server id => its PC,
     *               'remote' => the servers on other PCs than the proxy's, as setProxyRoutes() takes them, with 'reachable' added].
     */
    private static function nodeProxyView(string $proxyId):array{
        $pcs = self::nodeProxyBackends();
        $map = self::nodeServerMap();
        $mapChanged = false;
        $pcOf = [];
        foreach($pcs as $pc => $servers){
            $pc = (string) $pc;
            if($servers === null){
                // A PC that can't be reached: its servers as last seen.
                foreach($map as $id => $known){
                    if(($known['node'] ?? null) === $pc){
                        $pcOf[(string) $id] ??= $pc;
                    }
                }
                continue;
            }
            foreach($servers as $id => $server){
                $id = (string) $id;
                if(isset($pcOf[$id])){
                    continue; // The same id on two PCs, the first is used, see nodeMerge()
                }
                $pcOf[$id] = $pc;
                // A server made on a node by hand that the servers list hasn't shown yet, so actions for it go to the right PC.
                if($pc !== "" && ($map[$id]['node'] ?? null) !== $pc){
                    $map[$id] = ['node' => $pc] + ($map[$id] ?? []);
                    $map[$id]['node'] = $pc;
                    $mapChanged = true;
                }
            }
        }
        if($mapChanged){
            self::nodeSaveServerMap($map);
        }

        $proxyPc = $pcOf[$proxyId] ?? (self::serverNode($proxyId) ?? "");
        $remote = [];
        $hosts = [];
        foreach($pcOf as $id => $pc){
            if($pc === $proxyPc){
                continue;
            }
            $server = is_array($pcs[$pc] ?? null) ? ($pcs[$pc][$id] ?? null) : null;
            if($server === null){
                // On a PC that can't be reached, the proxy keeps the address it already has for it.
                $remote[$id] = ['node' => $pc, 'address' => null, 'proxy' => ($map[$id]['type'] ?? "") === "velocity", 'whitelist' => false, 'reachable' => false];
                continue;
            }
            $hosts[$pc] ??= self::nodeHostFor($pc, $proxyPc) ?? false;
            $remote[$id] = [
                'node' => $pc,
                'address' => $hosts[$pc] === false ? null : $hosts[$pc] . ":" . (int) ($server['port'] ?? 0),
                'proxy' => (bool) ($server['proxy'] ?? false),
                'whitelist' => (bool) ($server['whitelist'] ?? false),
                'reachable' => true
            ];
        }
        return ['pcs' => $pcs, 'proxyPc' => $proxyPc, 'pcOf' => $pcOf, 'remote' => $remote];
    }
    /**
     * The server-ip each server used by a proxy should have: "" if a proxy on another PC uses it, as that needs to reach it over the network,
     * otherwise "127.0.0.1". Null where it can't be known, as a PC that can't be reached might have a proxy that uses it.
     *
     * @param array $uses Proxy id => the server ids it uses, in place of what its velocity.toml has, for routes being saved.
     */
    private static function nodeProxyServerIps(array $view, array $uses=[]):array{
        $usedFrom = [];
        foreach($view['pcs'] as $pc => $servers){
            foreach(is_array($servers) ? $servers : [] as $proxyId => $server){
                if(empty($server['proxy'])){
                    continue;
                }
                foreach($uses[(string) $proxyId] ?? ($server['uses'] ?? []) as $usedId){
                    $usedFrom[(string) $usedId][(string) $pc] = true;
                }
            }
        }
        $someoneMissing = in_array(null, $view['pcs'], true);
        $serverIps = [];
        foreach($usedFrom as $id => $fromPcs){
            $id = (string) $id;
            if(!isset($view['pcOf'][$id])){
                continue;
            }
            $fromElsewhere = array_diff(array_map('strval', array_keys($fromPcs)), [$view['pcOf'][$id]]) !== [];
            $serverIps[$id] = $fromElsewhere ? "" : ($someoneMissing ? null : "127.0.0.1");
        }
        return $serverIps;
    }
    /**
     * Runs a proxy's manager action, giving it the servers on other PCs, and does the parts of it for those servers on their own PCs.
     * Only the main PC does this, nodes never send anything to each other or to the main PC.
     */
    private static function nodeProxy(string $proxyId, string $action, mixed $extra):array{
        $extra = is_array($extra) ? $extra : [];
        $view = self::nodeProxyView($proxyId);
        $proxyPc = $view['proxyPc'];
        $onProxyPc = fn(array $serverIps) => array_filter($serverIps, fn($id) => ($view['pcOf'][(string) $id] ?? null) === $proxyPc, ARRAY_FILTER_USE_KEY);
        $manage = function(string $id, string $managerAction, array $data):array{
            $result = self::nodeCallById("manage", [$id, $managerAction, $data]);
            return is_array($result) ? $result : ['success' => false, 'error' => "No answer from the server manager"];
        };
        $extra['remote'] = array_map(fn($server) => array_diff_key($server, ['reachable' => true]), $view['remote']);

        if($action === "proxyRoutes"){
            return $manage($proxyId, "proxyRoutes", $extra);
        }

        if($action === "proxySaveRoutes"){
            // The servers the new routes use, for where each server needs to listen.
            $refs = array_merge(is_array($extra['default'] ?? null) ? $extra['default'] : [$extra['default'] ?? ""], is_array($extra['keep'] ?? null) ? $extra['keep'] : []);
            foreach(is_array($extra['routes'] ?? null) ? $extra['routes'] : [] as $route){
                $refs = array_merge($refs, is_array($route['servers'] ?? null) ? $route['servers'] : [$route['server'] ?? "", $route['backup'] ?? ""]);
            }
            $newUses = [];
            foreach($refs as $ref){
                if(is_string($ref) && preg_match('/^s?(\d{3})$/', trim($ref), $m) === 1){
                    $newUses[] = $m[1];
                }
            }
            $serverIps = self::nodeProxyServerIps($view, [$proxyId => $newUses]);
            $extra['serverIps'] = $onProxyPc($serverIps);
            $result = $manage($proxyId, "proxySaveRoutes", $extra);
            if(empty($result['success'])){
                return $result;
            }
            // Servers on other PCs that the proxy uses now listen on the network, so it can reach them.
            $result['warnings'] = [];
            foreach($result['usedIds'] ?? [] as $usedId){
                $usedId = (string) $usedId;
                $pc = $view['pcOf'][$usedId] ?? null;
                if($pc === null || $pc === $proxyPc || ($serverIps[$usedId] ?? null) !== ""){
                    continue;
                }
                if(!($view['remote'][$usedId]['reachable'] ?? false)){
                    $result['warnings'][] = "Server " . $usedId . " is on " . $pc . ", which can't be reached, so its server-ip couldn't be checked";
                    continue;
                }
                $set = $manage($usedId, "proxySetServerIp", ['serverIp' => ""]);
                if(empty($set['success'])){
                    $result['warnings'][] = "Server " . $usedId . " on " . $pc . ": " . ($set['error'] ?? "server-ip couldn't be changed");
                    continue;
                }
                if(!empty($set['changed'])){
                    $result['serverIpChanged'][] = $usedId;
                    if(!empty($set['running'])){
                        $result['restartNeeded'][] = $usedId;
                    }
                }
            }
            return $result;
        }

        if($action === "proxyChecks"){
            $serverIps = self::nodeProxyServerIps($view);
            $extra['serverIps'] = $onProxyPc($serverIps);
            $extra['forMain'] = true;
            $result = $manage($proxyId, "proxyChecks", $extra);
            $secret = $result['secret'] ?? null;
            unset($result['secret']);
            if(empty($result['success']) || !is_array($result['checks'] ?? null)){
                return $result;
            }
            foreach($result['checks']['servers'] as &$server){
                $server['node'] = $proxyPc;
            }
            unset($server);

            // Servers on other PCs are checked there.
            $map = self::nodeServerMap();
            foreach($result['checks']['remote'] ?? [] as $id => $remoteServer){
                $id = (string) $id;
                $pc = (string) ($view['remote'][$id]['node'] ?? ($map[$id]['node'] ?? ""));
                $base = ['name' => (string) ($map[$id]['name'] ?? $id), 'type' => (string) ($map[$id]['type'] ?? "unknown"), 'proxyName' => $remoteServer['proxyName'], 'node' => $pc, 'job' => null];
                if(!($view['remote'][$id]['reachable'] ?? false)){
                    $result['checks']['servers'][$id] = $base + ['state' => "unreachable", 'checks' => [['ok' => false, 'level' => "warning", 'text' => ($pc === "" ? "This PC" : $pc) . " can't be reached, so this server can't be checked", 'fix' => null]]];
                    continue;
                }
                $checked = $manage($id, "proxyServerChecks", [
                    'secret' => $secret,
                    'address' => $remoteServer['address'],
                    'expectedAddress' => $view['remote'][$id]['address'],
                    'serverIp' => array_key_exists($id, $serverIps) ? $serverIps[$id] : "",
                    'reached' => $remoteServer['reached']
                ]);
                if(empty($checked['success']) || !is_array($checked['server'] ?? null)){
                    $result['checks']['servers'][$id] = $base + ['state' => "unknown", 'checks' => [['ok' => false, 'level' => "warning", 'text' => "It couldn't be checked: " . ($checked['error'] ?? "no answer"), 'fix' => null]]];
                    continue;
                }
                $result['checks']['servers'][$id] = $checked['server'] + ['proxyName' => $remoteServer['proxyName'], 'node' => $pc];
            }
            unset($result['checks']['remote']);
            return $result;
        }

        // proxyFix
        $serverIps = self::nodeProxyServerIps($view);
        $serverId = is_string($extra['server'] ?? null) ? $extra['server'] : "";
        $pc = $serverId === "" ? $proxyPc : ($view['pcOf'][$serverId] ?? $proxyPc);
        if($pc === $proxyPc){
            $extra['serverIps'] = $onProxyPc($serverIps);
            return $manage($proxyId, "proxyFix", $extra);
        }
        if(!($view['remote'][$serverId]['reachable'] ?? false)){
            return ['success' => false, 'error' => $pc . " can't be reached", 'restart' => null];
        }
        $context = $manage($proxyId, "proxyContext", ['remote' => $extra['remote']]);
        if(empty($context['success'])){
            return ['success' => false, 'error' => $context['error'] ?? "The proxy couldn't be read", 'restart' => null];
        }
        if(!in_array($serverId, array_map('strval', array_filter($context['routes']['serverIds'] ?? [])), true)){
            return ['success' => false, 'error' => "Server " . $serverId . " isn't behind this proxy", 'restart' => null];
        }
        return $manage($serverId, "proxyServerFix", [
            'fix' => is_string($extra['fix'] ?? null) ? $extra['fix'] : "",
            'secret' => $context['secret'] ?? null,
            'serverIp' => is_string($serverIps[$serverId] ?? null) ? $serverIps[$serverId] : ""
        ]);
    }
    /**
     * Gives proxies on other PCs a server's new port.
     *
     * @return array The ids of the proxies that were changed.
     */
    private static function nodeProxyPortChanged(string $id):array{
        $pcs = self::nodeProxyBackends();
        $serverPc = null;
        foreach($pcs as $pc => $servers){
            if(is_array($servers) && isset($servers[$id])){
                $serverPc = (string) $pc;
                break;
            }
        }
        $updated = [];
        foreach($pcs as $pc => $servers){
            foreach(is_array($servers) ? $servers : [] as $proxyId => $server){
                if(!empty($server['proxy']) && (string) $pc !== $serverPc && in_array($id, $server['uses'] ?? [], true)){
                    $result = self::nodeProxy((string) $proxyId, "proxyFix", ['fix' => "proxyAddresses"]);
                    if(!empty($result['success'])){
                        $updated[] = (string) $proxyId;
                    }
                    else{
                        mklog(2, "Failed to give proxy " . $proxyId . " the new port of server " . $id . ": " . ($result['error'] ?? ""));
                    }
                }
            }
        }
        return $updated;
    }
    /**
     * Creates a server on this PC or a node, with an id no other PC uses.
     *
     * @param string $nodeName The node, "" for this PC.
     * @return string|false The new server's id, or false on failure.
     */
    public static function createServerOn(string $nodeName, array $version=[], array $serverData=[]):string|false{
        if($nodeName !== "" && !isset(self::nodes()[$nodeName])){
            mklog(2, "There is no PC called " . $nodeName);
            return false;
        }
        // Every PC's servers are checked first, so the map knows every id in use.
        $states = self::nodes() === [] ? null : self::nodeMerge("getManagerStates", "manager_getServerStates", [false]);
        $used = array_merge(array_map('strval', self::allServers() ?: []), array_map('strval', array_keys(self::creatingServers())), array_map('strval', array_keys(self::retiredIds())), array_keys(self::nodeServerMap()), is_array($states) ? array_map('strval', array_keys($states)) : []);
        $id = null;
        for($number = 1; $number <= 999; $number++){
            $candidate = str_pad((string) $number, 3, "0", STR_PAD_LEFT);
            if(!in_array($candidate, $used, true)){
                $id = $candidate;
                break;
            }
        }
        if($id === null){
            mklog(2, "Every server id (001 to 999) is in use");
            return false;
        }

        // Types made with an installer (Forge, NeoForge) take minutes, so they are made in the background, see queueCreate().
        $full = self::makeVersionInfo($version);
        $typeInfo = is_array($full) ? self::serverTypeInfo($full['type'], $full['version'], $full['specialVersion']) : null;
        $background = is_array($typeInfo) && is_string($typeInfo['setup']['installerFunction'] ?? null);
        if(is_array($full)){
            $version = $full;
        }

        if($nodeName === ""){
            if($background){
                $queued = self::queueCreate($version, $serverData, $id);
                if(!$queued['success']){
                    mklog(2, "Failed to start making server " . $id . ": " . $queued['error']);
                    return false;
                }
                return $id;
            }
            return self::createServer($version, $serverData, $id);
        }
        $result = self::nodeForward($nodeName, $background ? "queueCreate" : "createServer", [$version, $serverData, $id]);
        $made = $background ? (is_array($result['result']) && ($result['result']['success'] ?? false) === true ? $id : null) : $result['result'];
        if(!$result['success'] || !is_string($made)){
            $error = $background && is_array($result['result']) ? (string) ($result['result']['error'] ?? "") : $result['error'];
            mklog(2, "Failed to create the server on " . $nodeName . ($error !== "" ? ": " . $error : ""));
            return false;
        }
        $map = self::nodeServerMap();
        $map[$made] = ['node' => $nodeName];
        self::nodeSaveServerMap($map);
        return $made;
    }
    /**
     * Makes a server in the background, for types made with an installer: a separate PHP-CLI process (createWorker()) runs
     * createServer(), so the server manager and communicator carry on while the installer runs. Until it has finished the server is
     * listed by getManagerStates with the state "installing", and creationStatus() says how it is going.
     * @internal Use createServerOn(), which picks an id no PC uses.
     *
     * @return array ['success' => bool, 'error' => why it couldn't be started].
     */
    public static function queueCreate(array $version, array $serverData, string $id):array{
        $fail = fn(string $error) => ['success' => false, 'error' => $error];
        if(preg_match('/^\d{3}$/', $id) !== 1 || $id === "000"){
            return $fail("Invalid server id " . $id);
        }
        $serversPath = self::serverDir();
        if(!is_string($serversPath)){
            return $fail("The servers folder couldn't be found");
        }
        if(file_exists(self::joinPath($serversPath, $id)) || self::creationInfo($id) !== null){
            return $fail("Server " . $id . " already exists on this PC");
        }
        $version = self::makeVersionInfo($version);
        if(!is_array($version) || !self::validVersionInfo($version) || !is_array(self::serverTypeInfo($version['type'], $version['version'], $version['specialVersion']))){
            return $fail("The version couldn't be found");
        }

        $stateFile = self::creationStateFile($id);
        $log = $stateFile === "" ? "" : substr($stateFile, 0, -strlen(".json")) . ".log";
        if($stateFile === ""){
            return $fail("The folder for servers being made couldn't be made");
        }
        $state = [
            'status' => "running",
            'startedAt' => time(),
            'version' => $version,
            'serverData' => $serverData
        ];
        if(!self::writeFileSafely($stateFile, (string) json_encode($state))){
            return $fail($stateFile . " couldn't be written");
        }
        $process = @proc_open(
            [PHP_BINARY, "cli.php", "command", "timetest mcservers::createWorker('" . $id . "');", "no-loop", "true"],
            [0 => ['file', self::nullDevice(), 'r'], 1 => ['file', $log, 'w'], 2 => ['redirect', 1]],
            $pipes,
            getcwd()
        );
        if(!is_resource($process)){
            @unlink($stateFile);
            return $fail("The process that makes the server couldn't be started");
        }
        // Closed by the server manager once it has finished, see manager_reapCreateWorkers().
        self::$createWorkers[$id] = $process;
        mklog(1, "Making server " . $id . " (" . $version['type'] . " " . $version['version'] . ") in the background");
        return ['success' => true, 'error' => ""];
    }
    /**
     * Makes a server for queueCreate(), in a process of its own.
     * @internal
     */
    public static function createWorker(string $id):void{
        $stateFile = preg_match('/^\d{3}$/', $id) === 1 ? self::creationStateFile($id) : "";
        $state = $stateFile !== "" ? json_decode((string) @file_get_contents($stateFile), true) : null;
        if(!is_array($state) || ($state['status'] ?? null) !== "running" || !is_array($state['version'] ?? null)){
            mklog(2, "There is no server " . $id . " to make");
            return;
        }
        $made = self::createServer($state['version'], is_array($state['serverData'] ?? null) ? $state['serverData'] : [], $id);
        $state['status'] = "done";
        $state['finishedAt'] = time();
        $state['success'] = $made === $id;
        $state['error'] = $made === $id ? "" : (self::$lastCreateError !== "" ? self::$lastCreateError : "The server couldn't be made");
        // A server that was made but whose last steps failed (e.g. setting its ports) is still there.
        $state['exists'] = self::validateId($id, false);
        if(!self::writeFileSafely($stateFile, (string) json_encode($state))){
            mklog(3, "Failed to save how making server " . $id . " went to " . $stateFile);
        }
    }
    /**
     * How making a server is going.
     *
     * @return array ['status' => creating, done (the server is there), failed or unknown (no server with that id is being or was
     * made), 'error', 'type', 'version', 'specialVersion', 'name', 'startedAt', 'finishedAt'].
     */
    public static function creationStatus(string $id):array{
        $state = preg_match('/^\d{3}$/', $id) === 1 ? self::creationInfo($id, true) : null;
        $status = [
            'status' => "unknown",
            'error' => "",
            'type' => (string) ($state['version']['type'] ?? ""),
            'version' => (string) ($state['version']['version'] ?? ""),
            'specialVersion' => (string) ($state['version']['specialVersion'] ?? ""),
            'name' => (string) ($state['serverData']['name'] ?? ""),
            'startedAt' => $state['startedAt'] ?? null,
            'finishedAt' => $state['finishedAt'] ?? null
        ];
        if($state !== null && $state['status'] === "running"){
            $status['status'] = "creating";
        }
        elseif(preg_match('/^\d{3}$/', $id) === 1 && self::validateId($id, false)){
            // Made, possibly since an earlier try with the same id failed.
            $status['status'] = "done";
            $status['error'] = $state !== null && !$state['success'] && ($state['exists'] ?? false) ? (string) ($state['error'] ?? "") : "";
        }
        elseif($state !== null && !$state['success']){
            $status['status'] = "failed";
            $status['error'] = (string) ($state['error'] ?? "");
        }
        return $status;
    }
    /**
     * creationStatus() of a server on any PC. A server a node failed to make is forgotten, so its id can be used again.
     * @internal Called by communicator_server for the creationStatus action.
     */
    public static function creationStatusOn(string $id):array{
        $result = self::nodeCall("creationStatus", $id);
        if(!is_array($result)){
            return ['status' => "unknown", 'error' => "The PC the server is being made on couldn't be reached"];
        }
        if($result['status'] === "failed" && isset(self::nodeServerMap()[$id]) && self::serverNode($id) !== null){
            self::nodeForgetServer($id);
        }
        return $result;
    }
    /**
     * A server being made in the background, or made in the last day, from its file in the servers' creating folder.
     * One that has been going for longer than an installer can take is taken to have stopped along the way.
     *
     * @param boolean $finished Also return one that has finished.
     */
    private static function creationInfo(string $id, bool $finished=false):?array{
        $file = self::creationStateFile($id, false);
        if($file === "" || !is_file($file)){
            return null;
        }
        $state = json_decode((string) @file_get_contents($file), true);
        if(!is_array($state) || !in_array($state['status'] ?? null, ["running", "done"], true)){
            return null;
        }
        if($state['status'] === "running" && time() - (int) ($state['startedAt'] ?? 0) > self::UPDATE_TIMEOUT_SECONDS){
            $state['status'] = "done";
            $state['success'] = false;
            $state['error'] = "Making the server stopped without finishing";
        }
        if($state['status'] === "done" && (!$finished || time() - (int) ($state['finishedAt'] ?? $state['startedAt'] ?? 0) > 86400)){
            return null;
        }
        return $state;
    }
    /**
     * The servers this PC is making in the background, see queueCreate().
     *
     * @return array id => the file's contents.
     */
    private static function creatingServers():array{
        $file = self::creationStateFile("000", false);
        if($file === ""){
            return [];
        }
        $creating = [];
        foreach(glob(dirname($file) . DIRECTORY_SEPARATOR . "[0-9][0-9][0-9].json") ?: [] as $path){
            $id = basename($path, ".json");
            $state = self::creationInfo($id);
            if($state !== null && $state['status'] === "running"){
                $creating[$id] = $state;
            }
        }
        return $creating;
    }
    /**
     * The file saying what a server being made in the background is, and how it went, in the servers' creating folder.
     *
     * @param boolean $make Make the creating folder if it isn't there.
     * @return string The path, or "" if the folder couldn't be found or made.
     */
    private static function creationStateFile(string $id, bool $make=true):string{
        $dir = self::serverDir();
        if(!is_string($dir)){
            return "";
        }
        $dir = self::joinPath($dir, "creating");
        if($make && !self::ensureDir($dir)){
            return "";
        }
        return self::joinPath($dir, $id . ".json");
    }
    /**
     * Closes the processes making servers that have finished.
     */
    private static function manager_reapCreateWorkers():void{
        foreach(self::$createWorkers as $id => $process){
            $status = is_resource($process) ? proc_get_status($process) : ['running' => false];
            if(!$status['running']){
                if(is_resource($process)){
                    proc_close($process);
                }
                unset(self::$createWorkers[$id]);
            }
        }
    }

    /**
     * What a PC tells the main PC about itself.
     * @internal
     */
    public static function nodeHello():array{
        $info = json::readFile('packages/mcservers/information.json');
        $communicatorServer = json::readFile('packages/communicator_server/information.json');
        $communicator = json::readFile('packages/communicator/information.json');
        return [
            'mcservers' => is_array($info) ? (string) ($info['version'] ?? "") : "",
            'communicatorServer' => is_array($communicatorServer) ? (string) ($communicatorServer['version'] ?? "") : "",
            'communicator' => is_array($communicator) ? (string) ($communicator['version'] ?? "") : "",
            'name' => class_exists('communicator') ? communicator::getName() : "",
            'os' => PHP_OS_FAMILY,
            'servers' => array_map('strval', self::allServers() ?: [])
        ];
    }
    /**
     * The PCs, starting with this one, and whether each can be reached.
     *
     * @return array A list of ['name' ("" for this PC), 'label', 'address', 'port', 'reachable', 'error', 'mcservers' (version), 'os', 'servers' (count)].
     */
    public static function listNodes():array{
        $self = self::nodeHello();
        $list = [[
            'name' => "",
            'label' => "This PC (" . $self['name'] . ")",
            'address' => "",
            'port' => null,
            'reachable' => true,
            'error' => "",
            'mcservers' => $self['mcservers'],
            'os' => $self['os'],
            'servers' => count($self['servers'])
        ]];
        foreach(self::nodes() as $nodeName => $node){
            unset(self::$nodeStatus[$nodeName]);
            $result = self::nodeForward((string) $nodeName, "nodeHello", []);
            $hello = $result['success'] && is_array($result['result']) ? $result['result'] : null;
            $list[] = [
                'name' => (string) $nodeName,
                'label' => (string) $nodeName,
                'address' => (string) $node['address'],
                'port' => (int) $node['port'],
                'reachable' => $hello !== null,
                'error' => $hello === null ? $result['error'] : "",
                'mcservers' => $hello['mcservers'] ?? null,
                'os' => $hello['os'] ?? null,
                'servers' => $hello !== null ? count((array) ($hello['servers'] ?? [])) : count(array_filter(self::nodeServerMap(), fn($known) => ($known['node'] ?? null) === $nodeName))
            ];
        }
        return $list;
    }
    /**
     * Adds a node, or changes one with the same name. It must be reachable with the password given, and its servers can't use ids another PC uses.
     *
     * @param string $password The node's communicator password as typed, "" to keep the saved one when changing a node.
     * @return array ['success' => bool, 'error' => string, 'servers' => the ids of its servers].
     */
    public static function saveNode(string $nodeName, string $address, int $port, string $password):array{
        $fail = fn(string $error) => ['success' => false, 'error' => $error, 'servers' => []];
        $nodeName = strtolower(trim($nodeName));
        $address = trim($address);
        if(preg_match('/^[a-z0-9][a-z0-9_-]{0,31}$/', $nodeName) !== 1){
            return $fail("The name must be 1 to 32 letters, numbers, - or _");
        }
        if($address === "" || preg_match('/^[A-Za-z0-9.-]+$/', $address) !== 1){
            return $fail("The address must be an IP address or a computer name");
        }
        if($port < 1 || $port > 65535){
            return $fail("The port must be from 1 to 65535");
        }
        $nodes = self::nodes();
        if($password === ""){
            if(!isset($nodes[$nodeName])){
                return $fail("Enter the communicator password of " . $nodeName);
            }
            $encoded = (string) $nodes[$nodeName]['password'];
        }
        else{
            $encoded = base64_encode($password);
        }
        $node = ['address' => $address, 'port' => $port, 'password' => $encoded];

        unset(self::$nodeStatus[$nodeName]);
        $result = self::nodeForward($nodeName, "nodeHello", [], $node);
        if(!$result['success'] || !is_array($result['result'])){
            return $fail($result['error']);
        }
        $hello = $result['result'];
        $servers = array_map('strval', (array) ($hello['servers'] ?? []));

        // Ids must be unique across every PC.
        $taken = [];
        foreach($servers as $id){
            $owner = in_array($id, array_map('strval', self::allServers() ?: []), true) ? "this PC" : null;
            $known = self::nodeServerMap()[$id]['node'] ?? null;
            if($owner === null && is_string($known) && $known !== $nodeName){
                $owner = $known;
            }
            if($owner !== null){
                $taken[] = $id . " (also on " . $owner . ")";
            }
        }
        if($taken !== []){
            return $fail("Its servers use ids another PC already uses: " . implode(", ", $taken) . ". Change those first");
        }

        $nodes[$nodeName] = $node;
        if(!settings::set('nodes', $nodes, true)){
            return $fail("Failed to save the PC");
        }
        $map = self::nodeServerMap();
        foreach($servers as $id){
            $map[$id] = ($map[$id] ?? []) + ['node' => $nodeName];
        }
        self::nodeSaveServerMap($map);
        mklog(1, "Saved PC " . $nodeName . " (" . $address . ":" . $port . ") with " . count($servers) . " servers");
        return ['success' => true, 'error' => "", 'servers' => $servers];
    }
    /**
     * Removes a node. Its servers carry on running there, but aren't shown or managed from here any more.
     */
    public static function removeNode(string $nodeName):bool{
        $nodes = self::nodes();
        if(!isset($nodes[$nodeName])){
            return false;
        }
        unset($nodes[$nodeName]);
        if(!settings::set('nodes', $nodes, true)){
            return false;
        }
        self::nodeSaveServerMap(array_filter(self::nodeServerMap(), fn($known) => ($known['node'] ?? null) !== $nodeName));
        unset(self::$nodeStatus[$nodeName]);
        mklog(1, "Removed PC " . $nodeName);
        return true;
    }

    /**
     * File browsing on any PC, for the website's file viewer.
     *
     * @param string $nodeName The node, "" for this PC.
     * @param string $operation "list", "read" or "write".
     * @return mixed For list: a list of ['isDir', 'path', 'modified', 'size' (text), 'isBinary'], or null if it isn't a folder.
     *               For read: ['isFile' => bool, 'contents' => string or null]. For write: bool.
     */
    public static function nodeFiles(string $nodeName, string $operation, string $path, ?string $contents=null):mixed{
        if($nodeName === ""){
            return self::nodeFilesLocal($operation, $path, $contents);
        }
        $result = self::nodeForward($nodeName, "nodeFiles", [$operation, $path, $contents]);
        return $result['success'] ? $result['result'] : null;
    }
    /**
     * @internal
     */
    public static function nodeFilesLocal(string $operation, string $path, ?string $contents=null):mixed{
        if($operation === "read"){
            if(!is_file($path)){
                return ['isFile' => false, 'contents' => null];
            }
            $text = @file_get_contents($path);
            return ['isFile' => true, 'contents' => is_string($text) ? $text : null];
        }
        if($operation === "write"){
            return is_string($contents) && @file_put_contents($path, $contents) !== false;
        }
        if(!is_dir($path)){
            return null;
        }
        $list = [];
        foreach(scandir($path) ?: [] as $name){
            if($name === "." || $name === ".."){
                continue;
            }
            $file = rtrim($path, "\\/") . DIRECTORY_SEPARATOR . $name;
            $isDir = is_dir($file);
            $isBinary = false;
            if(!$isDir){
                $handle = @fopen($file, "rb");
                $isBinary = $handle === false || str_contains((string) fread($handle, 1024), "\0");
                if($handle !== false){
                    fclose($handle);
                }
            }
            $list[] = [
                'isDir' => $isDir,
                'path' => $file,
                'modified' => (int) @filemtime($file),
                'size' => $isDir ? "" : files::formatBytes((int) @filesize($file)),
                'isBinary' => $isBinary
            ];
        }
        return $list;
    }

    //Moving servers
    /*
     * A stopped server can be moved to another PC (see Nodes). The main PC starts a background PHP-CLI process (moveWorker()) that copies the
     * server's files in pieces of up to 1 MB through the communicators. Each piece is a short request, so every PC keeps answering while a server moves.
     * The PC the server is on won't start it while it moves (a lock file in its folder), and the main PC won't change it.
     * Once copied, the server is moved out of the way on its old PC and put in place on its new one, then deleted from its old PC. Its backups stay on its old PC.
     * Its automatic backup state (when it was last due, whether it was used since) goes with it, so it isn't due a backup straight away.
     * Proxies that use it, or that it is, are given its new address once it has moved.
     */
    private const MOVE_LOCK_FILE = "mcservers-moving.json";
    private const UPDATE_TIMEOUT_SECONDS = 3600;
    private const PROXY_TYPES = ["velocity", "waterfall", "bungeecord"]; // Server types whose version isn't a Minecraft version
    // Each request has a cost of its own (on Windows around 12 ms between two PCs), so pieces are 8 MB, which a request takes several of when
    // they are small files. communicator before 1.10.1 copies what is left of a message for every 8 KB it sends, which gets slow for messages
    // of several MB, and mcservers before 1.37.0 takes pieces of up to 1 MB, so with either on the other PC pieces are 1 MB.
    private const MOVE_PIECE_BYTES = 8388608;
    private const MOVE_SMALL_PIECE_BYTES = 1048576;
    private const MOVE_DONE_STATES = ["done", "failed"];

    /**
     * Starts moving a stopped server to another PC. Only the main PC moves servers, one at a time.
     *
     * @param string $id The server.
     * @param string $to The PC to move it to, "" for the main PC.
     * @return array ['success' => bool, 'error' => string, 'token' => the move's id].
     */
    public static function moveServer(string $id, string $to):array{
        $fail = fn(string $error) => ['success' => false, 'error' => $error, 'token' => null];
        if(self::nodes() === []){
            return $fail("There are no other PCs, add one on the Nodes page first");
        }
        if(preg_match('/^\d{3}$/', $id) !== 1){
            return $fail("Invalid server id");
        }
        if($to !== "" && !isset(self::nodes()[$to])){
            return $fail("There is no PC called " . $to);
        }
        foreach(self::moveBusyJobs() as $job){
            return $fail("Server " . $job['id'] . " is being moved, one server is moved at a time");
        }

        $pcs = self::nodeProxyBackends();
        $from = null;
        foreach($pcs as $pc => $servers){
            if(is_array($servers) && isset($servers[$id])){
                $from = (string) $pc;
                break;
            }
        }
        if($from === null){
            return $fail("Server " . $id . " wasn't found on any PC that can be reached");
        }
        if($from === $to){
            return $fail("Server " . $id . " is already on " . self::pcLabel($to));
        }
        if(!is_array($pcs[$to] ?? null)){
            return $fail(ucfirst(self::pcLabel($to)) . " can't be reached");
        }
        // Both PCs need to know how to move servers, and the one receiving it a communicator_server that doesn't keep every piece in memory.
        $pieceBytes = self::MOVE_PIECE_BYTES;
        foreach([$from, $to] as $pc){
            $hello = $pc === "" ? self::nodeHello() : (self::nodeForward($pc, "nodeHello", [])['result'] ?? null);
            if(!is_array($hello) || version_compare((string) ($hello['mcservers'] ?? "0"), "1.33.0", "<")){
                return $fail(ucfirst(self::pcLabel($pc)) . " needs mcservers 1.33.0 or newer to move servers");
            }
            // The main PC's own side is read or written by the moving process itself, without its communicator.
            if($pc !== "" && (version_compare((string) ($hello['mcservers'] ?? "0"), "1.37.0", "<") || version_compare((string) ($hello['communicator'] ?? "0"), "1.10.1", "<"))){
                $pieceBytes = self::MOVE_SMALL_PIECE_BYTES;
            }
            if($pc === $to && version_compare((string) ($hello['communicatorServer'] ?? "0"), "1.19.2", "<")){
                return $fail(ucfirst(self::pcLabel($pc)) . " needs communicator_server 1.19.2 or newer to receive a server, older versions keep every piece of it in memory until PHP-CLI is restarted");
            }
        }
        $port = (int) $pcs[$from][$id]['port'];
        foreach($pcs[$to] as $otherId => $server){
            if((int) ($server['port'] ?? 0) === $port){
                return $fail("Server " . $otherId . " on " . self::pcLabel($to) . " uses port " . $port . " too, change one of their ports first");
            }
        }

        $token = bin2hex(random_bytes(16));
        $lock = self::moveCall($from, "moveLock", [$id, $token, $to]);
        if(empty($lock['success'])){
            return $fail((string) ($lock['error'] ?? "Server " . $id . " couldn't be got ready to move"));
        }
        $job = [
            'token' => $token, 'id' => $id, 'name' => (string) ($lock['name'] ?? $id), 'from' => $from, 'to' => $to,
            'state' => "starting", 'error' => "", 'warnings' => [],
            'files' => 0, 'totalBytes' => 0, 'doneBytes' => 0, 'backups' => (int) ($lock['backups'] ?? 0), 'backupBytes' => (int) ($lock['backupBytes'] ?? 0),
            'pieceBytes' => $pieceBytes,
            'detached' => false, 'attached' => false, 'mainServer' => false,
            'startedAt' => time(), 'updatedAt' => time(), 'finishedAt' => null
        ];
        if(!self::moveWriteJob($job) || !self::moveStartWorker($token)){
            self::moveCall($from, "moveUnlock", [$id, $token]);
            $job['state'] = "failed";
            $job['error'] = "The moving process couldn't be started";
            self::moveWriteJob($job);
            return $fail($job['error']);
        }
        mklog(1, "Moving server " . $id . " from " . self::pcLabel($from) . " to " . self::pcLabel($to));
        return ['success' => true, 'error' => "", 'token' => $token];
    }
    /**
     * Moves that are going on or have finished, newest first.
     *
     * @param string $id Only the moves of this server, "" for all.
     * @return array A list of moveJobSummary().
     */
    public static function moveStatus(string $id=""):array{
        $jobs = [];
        foreach(self::moveJobs() as $job){
            if($id === "" || $job['id'] === $id){
                $jobs[] = self::moveJobSummary($job);
            }
        }
        return $jobs;
    }
    /**
     * A move for showing it: ['token', 'id', 'name', 'from', 'to', 'fromLabel', 'toLabel', 'state', 'done' (finished, well or not), 'error', 'warnings',
     * 'percent', 'doneBytes', 'totalBytes', 'files', 'backups', 'backupBytes', 'startedAt', 'finishedAt'].
     * The states are starting, listing, copying, finishing, cleaning, moved (waiting for the main PC to update proxies), done, failing (putting it back) and failed.
     */
    private static function moveJobSummary(array $job):array{
        $total = (int) ($job['totalBytes'] ?? 0);
        $percent = match(true){
            in_array($job['state'], ["moved", "done"], true) => 100,
            in_array($job['state'], ["finishing", "cleaning"], true) => 99,
            $total > 0 => (int) floor(min(98, 100 * (int) ($job['doneBytes'] ?? 0) / $total)),
            default => 0
        };
        return [
            'token' => $job['token'], 'id' => $job['id'], 'name' => $job['name'] ?? $job['id'],
            'from' => $job['from'], 'to' => $job['to'], 'fromLabel' => self::pcLabel($job['from']), 'toLabel' => self::pcLabel($job['to']),
            'state' => $job['state'], 'done' => in_array($job['state'], self::MOVE_DONE_STATES, true),
            'error' => (string) ($job['error'] ?? ""), 'warnings' => $job['warnings'] ?? [],
            'percent' => $percent, 'doneBytes' => (int) ($job['doneBytes'] ?? 0), 'totalBytes' => $total, 'files' => (int) ($job['files'] ?? 0),
            'backups' => (int) ($job['backups'] ?? 0), 'backupBytes' => (int) ($job['backupBytes'] ?? 0),
            'startedAt' => $job['startedAt'] ?? null, 'finishedAt' => $job['finishedAt'] ?? null
        ];
    }
    private static function pcLabel(string $pc):string{
        return $pc === "" ? "the main PC" : $pc;
    }

    // The moves, kept as files on the main PC so the moving process and the communicator can both read them.
    private static function moveFolder(string ...$parts):string|false{
        $serversDir = self::serverDir();
        if(!is_string($serversDir) || !self::ensureDir(self::joinPath($serversDir, "moving"))){
            return false;
        }
        return self::joinPath($serversDir, "moving", ...$parts);
    }
    private static function validMoveToken(mixed $token):bool{
        return is_string($token) && preg_match('/^[0-9a-f]{32}$/', $token) === 1;
    }
    private static function moveReadJob(string $token):?array{
        $file = self::validMoveToken($token) ? self::moveFolder("jobs", $token . ".json") : false;
        $job = is_string($file) && is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
        return is_array($job) && isset($job['token'], $job['id'], $job['state']) ? $job : null;
    }
    private static function moveWriteJob(array $job):bool{
        $folder = self::moveFolder("jobs");
        if(!is_string($folder) || !self::ensureDir($folder)){
            return false;
        }
        $job['updatedAt'] = time();
        return self::writeFileSafely(self::joinPath($folder, $job['token'] . ".json"), (string) json_encode($job, JSON_PRETTY_PRINT));
    }
    /**
     * Every move this PC has started, newest first. Only the latest 20 finished ones are kept.
     */
    private static function moveJobs():array{
        $folder = self::moveFolder("jobs");
        $jobs = [];
        foreach(is_string($folder) ? (glob(self::joinPath($folder, "*.json")) ?: []) : [] as $file){
            $job = self::moveReadJob(basename($file, ".json"));
            if($job !== null){
                $jobs[] = $job;
            }
        }
        usort($jobs, fn($a, $b) => ($b['startedAt'] ?? 0) <=> ($a['startedAt'] ?? 0));
        $finished = 0;
        foreach($jobs as $i => $job){
            if(in_array($job['state'], self::MOVE_DONE_STATES, true) && ++$finished > 20){
                @unlink(self::joinPath($folder, $job['token'] . ".json"));
                unset($jobs[$i]);
            }
        }
        return array_values($jobs);
    }
    /**
     * The moves going on: server id => job.
     */
    private static function moveBusyJobs():array{
        $busy = [];
        foreach(self::moveJobs() as $job){
            if(!in_array($job['state'], self::MOVE_DONE_STATES, true)){
                $busy[(string) $job['id']] = $job;
            }
        }
        return $busy;
    }
    /**
     * What can be done with a server while it moves: looking at it.
     */
    private static function moveAllowedWhileMoving(string $action, array $args):bool{
        if($action === "manage"){
            return in_array($args[1] ?? null, ["getStats", "backupStatus", "proxyRoutes", "proxyChecks"], true);
        }
        return in_array($action, ["serverInfo", "serverDir", "commonSettings", "backupOverview", "whatIsTheStartCommand", "parseServerPropertiesFile", "listContents"], true);
    }
    /**
     * Runs a move step on a PC ("" is the main PC). The moving process reaches the main PC through its communicator like any other,
     * so the steps always run in a communicator, where the server manager is.
     */
    private static function moveCall(string $pc, string $action, array $args):array{
        // Reading and writing the files only needs the files and the lock file, so the moving process does the main PC's side itself,
        // which saves a request through the communicator for every piece.
        if($pc === "" && (!self::$isMoveWorker || in_array($action, ["moveRead", "moveWrite"], true))){
            $result = self::nodeLocal($action, $args);
            return is_array($result) ? $result : ['success' => false, 'error' => $action . " failed"];
        }
        $node = null;
        if($pc === ""){
            $settings = class_exists('communicator_server') ? communicator_server::getSettings() : ['ip' => "127.0.0.1", 'port' => 8080];
            $node = ['address' => in_array($settings['ip'], ["0.0.0.0", ""], true) ? "127.0.0.1" : $settings['ip'], 'port' => $settings['port'], 'password' => communicator::getPasswordEncoded()];
        }
        // A PC that didn't answer once is tried a few more times, as a move takes a while.
        for($try = 1; ; $try++){
            unset(self::$nodeStatus[$pc === "" ? "the main PC" : $pc]);
            $forwarded = self::nodeForward($pc === "" ? "the main PC" : $pc, $action, $args, $node);
            if($forwarded['success'] || $try >= 5 || !str_contains($forwarded['error'], "couldn't be reached")){
                break;
            }
            sleep(3);
        }
        if(!$forwarded['success']){
            return ['success' => false, 'error' => $forwarded['error']];
        }
        return is_array($forwarded['result']) ? $forwarded['result'] : ['success' => false, 'error' => $action . " failed on " . self::pcLabel($pc)];
    }
    private static function moveStartWorker(string $token):bool{
        $null = self::nullDevice();
        $process = @proc_open(
            [PHP_BINARY, "cli.php", "command", "timetest mcservers::moveWorker('" . $token . "');", "no-loop", "true"],
            [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']],
            $pipes,
            getcwd()
        );
        if(!is_resource($process)){
            mklog(2, "Failed to start the process that moves servers");
            return false;
        }
        self::$moveWorkerProcs[$token] = $process;
        return true;
    }
    /**
     * Checks on moves, run by the main PC's server manager: once a server has moved, its proxies are given its new address.
     * A moving process that stopped part way is started again to put the server back, or to finish deleting its old files.
     */
    private static function moveTick():void{
        // Servers partly copied here by moves that failed while this PC couldn't be reached, once nothing has been written to them for 6 hours.
        $incoming = self::moveFolder("*-in");
        foreach(is_string($incoming) ? (glob($incoming, GLOB_ONLYDIR) ?: []) : [] as $dir){
            if(time() - (int) @filemtime($dir) > 21600 && self::deleteSome($dir, 1.0) === true){
                mklog(1, "Deleted " . $dir . ", left by a move that didn't finish");
            }
        }
        foreach(self::$moveWorkerProcs as $token => $process){
            $status = is_resource($process) ? proc_get_status($process) : ['running' => false];
            if(!$status['running']){
                if(is_resource($process)){
                    proc_close($process);
                }
                unset(self::$moveWorkerProcs[$token]);
            }
        }
        foreach(self::moveJobs() as $job){
            if(in_array($job['state'], self::MOVE_DONE_STATES, true)){
                continue;
            }
            if($job['state'] === "moved"){
                self::moveApply($job);
                continue;
            }
            // The process stopped (or PHP-CLI was restarted) without finishing.
            if(!isset(self::$moveWorkerProcs[$job['token']]) && time() - (int) ($job['updatedAt'] ?? 0) > 30){
                if(($job['restarts'] ?? 0) >= 3){
                    $job['state'] = "failed";
                    $job['error'] = trim(($job['error'] ?? "") . " The moving process kept stopping, server " . $job['id'] . " may need checking on " . self::pcLabel($job['from']) . " and " . self::pcLabel($job['to']) . " (in the moving folder of its servers folder).");
                    $job['finishedAt'] = time();
                    self::moveWriteJob($job);
                    continue;
                }
                $job['restarts'] = ($job['restarts'] ?? 0) + 1;
                $job['recover'] = true;
                if(!$job['attached'] && $job['state'] !== "failing"){
                    $job['state'] = "failing";
                    $job['error'] = "The moving process stopped part way";
                }
                self::moveWriteJob($job);
                mklog(2, "The process moving server " . $job['id'] . " stopped part way, starting it again to " . ($job['attached'] ? "finish" : "put the server back"));
                self::moveStartWorker($job['token']);
            }
        }
    }
    /**
     * Once a server has moved: the map of which PC has which server follows, and its proxies are given its new address.
     */
    private static function moveApply(array $job):void{
        self::nodeMerge("getManagerStates", "manager_getServerStates", [true]);
        $job['warnings'] = array_merge($job['warnings'] ?? [], self::nodeAfterMove((string) $job['id']));
        $job['state'] = "done";
        $job['finishedAt'] = time();
        self::moveWriteJob($job);
        mklog(1, "Moved server " . $job['id'] . " from " . self::pcLabel($job['from']) . " to " . self::pcLabel($job['to']));
    }
    /**
     * Gives proxies a moved server's new address: those that use it, or all its servers if it is a proxy. Its server-ip is set for where its proxies are.
     *
     * @return array Warnings about what couldn't be done.
     */
    private static function nodeAfterMove(string $id):array{
        $warnings = [];
        $pcs = self::nodeProxyBackends();
        $proxies = [];
        $isProxy = false;
        $uses = [];
        foreach($pcs as $pc => $servers){
            if($servers === null){
                $warnings[] = ucfirst(self::pcLabel((string) $pc)) . " can't be reached, so its proxies couldn't be given server " . $id . "'s new address";
                continue;
            }
            foreach($servers as $serverId => $server){
                if(empty($server['proxy'])){
                    continue;
                }
                if((string) $serverId === $id){
                    $isProxy = true;
                    $uses = $server['uses'] ?? [];
                    $proxies[] = $id;
                }
                elseif(in_array($id, $server['uses'] ?? [], true)){
                    $proxies[] = (string) $serverId;
                }
            }
        }
        foreach($proxies as $proxyId){
            $result = self::nodeProxy($proxyId, "proxyFix", ['fix' => "proxyAddresses"]);
            if(empty($result['success'])){
                $warnings[] = "Proxy " . $proxyId . " couldn't be given the new address" . ($isProxy && $proxyId === $id ? "es of its servers" : " of server " . $id) . ": " . ($result['error'] ?? "unknown error");
            }
        }
        if($proxies !== []){
            $serverIps = self::nodeProxyServerIps(self::nodeProxyView($id));
            foreach(array_unique(array_merge($isProxy ? [] : [$id], $uses)) as $serverId){
                if(!is_string($serverIps[$serverId] ?? null)){
                    continue;
                }
                $result = self::nodeCallById("manage", [(string) $serverId, "proxySetServerIp", ['serverIp' => $serverIps[$serverId]]]);
                if(empty($result['success'])){
                    $warnings[] = "Server " . $serverId . "'s server-ip couldn't be set: " . ($result['error'] ?? "unknown error");
                }
            }
        }
        return $warnings;
    }

    /**
     * The background process that moves a server, started by moveServer(). It copies the files from the old PC to the new one in pieces,
     * then moves the server over and deletes it from the old PC. If anything fails before it is in place on the new PC, it is put back.
     * @internal
     */
    public static function moveWorker(string $token):void{
        self::$isMoveWorker = true;
        $job = self::moveReadJob($token);
        if($job === null){
            mklog(2, "There is no move " . $token);
            return;
        }
        $save = function(array $changes) use (&$job):void{
            $job = array_merge($job, $changes);
            self::moveWriteJob($job);
        };
        $id = (string) $job['id'];
        $from = (string) $job['from'];
        $to = (string) $job['to'];
        $step = function(string $pc, string $action, array $args):array{
            $result = self::moveCall($pc, $action, $args);
            if(empty($result['success'])){
                throw new RuntimeException((string) ($result['error'] ?? $action . " failed"));
            }
            return $result;
        };

        try{
            if(!empty($job['recover']) && $job['state'] === "failing"){
                throw new RuntimeException((string) $job['error']);
            }
            if(!$job['attached']){
                $save(['state' => "listing"]);
                $list = $step($from, "moveList", [$id, $token]);
                $files = is_array($list['files'] ?? null) ? $list['files'] : [];
                $total = array_sum(array_map(fn($file) => (int) $file[1], $files));
                $save(['state' => "copying", 'files' => count($files), 'totalBytes' => $total, 'doneBytes' => 0]);
                $step($to, "moveBegin", [$id, $token, $list['dirs'] ?? [], $total]);

                // Pieces of files, together up to 8 MB a request (see MOVE_PIECE_BYTES), so small files go many at a time.
                $pieceBytes = min(self::MOVE_PIECE_BYTES, max(65536, (int) ($job['pieceBytes'] ?? self::MOVE_SMALL_PIECE_BYTES)));
                $done = 0;
                $lastSave = microtime(true);
                $batch = [];
                $batchBytes = 0;
                $send = function() use (&$batch, &$batchBytes, &$done, &$lastSave, $step, $save, $from, $to, $id, $token):void{
                    if($batch === []){
                        return;
                    }
                    $read = $step($from, "moveRead", [$id, $token, array_map(fn($piece) => [$piece[0], $piece[1], $piece[2]], $batch)]);
                    $items = [];
                    foreach($batch as $i => $piece){
                        $data = $read['pieces'][$i] ?? null;
                        if(!is_array($data)){
                            throw new RuntimeException("Part of " . $piece[0] . " wasn't read");
                        }
                        $items[] = [$piece[0], $piece[1], $data[0], $data[1], $piece[3], $piece[4]];
                    }
                    $step($to, "moveWrite", [$id, $token, $items]);
                    $done += $batchBytes;
                    $batch = [];
                    $batchBytes = 0;
                    if(microtime(true) - $lastSave >= 1){
                        $lastSave = microtime(true);
                        $save(['doneBytes' => $done]);
                    }
                };
                foreach($files as $file){
                    [$path, $size, $mtime] = [(string) $file[0], (int) $file[1], (int) $file[2]];
                    $offset = 0;
                    do{
                        $length = min($pieceBytes, $size - $offset);
                        if($batch !== [] && ($batchBytes + $length > $pieceBytes || count($batch) >= 500)){
                            $send();
                        }
                        $batch[] = [$path, $offset, $length, $size, $mtime];
                        $batchBytes += $length;
                        $offset += $length;
                    } while($offset < $size);
                }
                $send();

                $save(['state' => "finishing", 'doneBytes' => $total]);
                if(!$job['detached']){
                    $detached = $step($from, "moveDetach", [$id, $token]);
                    $save(['detached' => true, 'mainServer' => (bool) ($detached['mainServer'] ?? false)]);
                }
                $step($to, "moveAttach", [$id, $token, count($files), $total, $list['backupState'] ?? null, (bool) $job['mainServer']]);
                $save(['attached' => true]);
            }

            // It is on its new PC now, so deleting it from the old one can only leave files behind.
            $save(['state' => "cleaning"]);
            $warning = null;
            for($i = 0; $i < 2000; $i++){
                $cleaned = self::moveCall($from, "moveCleanup", [$id, $token]);
                if(empty($cleaned['success'])){
                    $warning = "Its old files on " . self::pcLabel($from) . " couldn't all be deleted: " . ($cleaned['error'] ?? "unknown error");
                    break;
                }
                if(!empty($cleaned['done'])){
                    break;
                }
            }
            $save(['state' => "moved", 'warnings' => array_merge($job['warnings'], $warning === null ? [] : [$warning])]);
        }
        catch(Throwable $e){
            $error = $e->getMessage();
            mklog(2, "Moving server " . $id . " failed: " . $error);
            $save(['state' => "failing", 'error' => $error]);
            $warnings = $job['warnings'];
            // Also tried when it isn't known to have been moved out of the way, in case that happened just before the process stopped.
            $back = self::moveCall($from, "moveReattach", [$id, $token, (bool) $job['mainServer']]);
            if(!empty($back['success'])){
                $save(['detached' => false]);
            }
            elseif($job['detached']){
                $warnings[] = "Server " . $id . " couldn't be put back on " . self::pcLabel($from) . ": " . ($back['error'] ?? "unknown error") . ". Its files are in the moving folder of its servers folder there";
            }
            for($i = 0; $i < 2000; $i++){
                $aborted = self::moveCall($to, "moveAbort", [$id, $token]);
                if(empty($aborted['success']) || !empty($aborted['done'])){
                    if(empty($aborted['success'])){
                        $warnings[] = "The files copied to " . self::pcLabel($to) . " couldn't all be deleted: " . ($aborted['error'] ?? "unknown error");
                    }
                    break;
                }
            }
            if(!$job['detached']){
                self::moveCall($from, "moveUnlock", [$id, $token]);
            }
            $save(['state' => "failed", 'error' => $error, 'warnings' => $warnings, 'finishedAt' => time()]);
        }
    }

    // The steps on the PC a server moves from.
    private static function moveLockInfo(string $id):?array{
        $dir = self::serverDir($id);
        $file = is_string($dir) ? self::joinPath($dir, self::MOVE_LOCK_FILE) : "";
        $lock = $file !== "" && is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
        return is_array($lock) ? $lock : null;
    }
    private static function moveLockMatches(string $id, string $token):bool{
        return self::validMoveToken($token) && self::validateId($id, false) && (self::moveLockInfo($id)['token'] ?? null) === $token;
    }
    /**
     * Gets a stopped server ready to move: it won't be started, backed up or changed until it has moved or is unlocked.
     * @internal
     */
    public static function moveLock(string $id, string $token, string $to):array{
        if(!self::validMoveToken($token) || !self::validateId($id, false)){
            return ['success' => false, 'error' => "Server " . $id . " isn't on this PC"];
        }
        $lock = self::moveLockInfo($id);
        if($lock !== null && ($lock['token'] ?? null) !== $token){
            return ['success' => false, 'error' => "Server " . $id . " is already being moved"];
        }
        $state = self::$serverStats[$id]['state'] ?? "stopped";
        if($state !== "stopped"){
            return ['success' => false, 'error' => "Server " . $id . " is " . $state . ", it can only be moved while it is stopped"];
        }
        if(isset(self::$backupJobs[$id])){
            return ['success' => false, 'error' => "Server " . $id . " has a backup, restore or update waiting, it can be moved once that is done"];
        }
        if(self::updateLockInfo($id) !== null){
            return ['success' => false, 'error' => "Server " . $id . " is being updated, it can be moved once that is done"];
        }
        if(network::ping("127.0.0.1", self::serverPort($id), 0.2)){
            return ['success' => false, 'error' => "Something is answering on server " . $id . "'s port " . self::serverPort($id) . ", is it still running?"];
        }
        $file = self::joinPath((string) self::serverDir($id), self::MOVE_LOCK_FILE);
        if(!self::writeFileSafely($file, (string) json_encode(['token' => $token, 'to' => $to, 'time' => time()]))){
            return ['success' => false, 'error' => "Server " . $id . "'s folder couldn't be written to"];
        }
        $backups = self::listBackups($id) ?: [];
        $info = self::serverInfo($id);
        return ['success' => true, 'error' => "", 'name' => (string) ($info['name'] ?? $id), 'backups' => count($backups), 'backupBytes' => array_sum(array_column($backups, 'size'))];
    }
    /**
     * @internal
     */
    public static function moveUnlock(string $id, string $token):array{
        if(self::moveLockMatches($id, $token)){
            @unlink(self::joinPath((string) self::serverDir($id), self::MOVE_LOCK_FILE));
        }
        return ['success' => true, 'error' => ""];
    }
    /**
     * The server's files and folders, its automatic backup state and whether it starts with PHP-CLI.
     * @internal
     */
    public static function moveList(string $id, string $token):array{
        if(!self::moveLockMatches($id, $token)){
            return ['success' => false, 'error' => "Server " . $id . " isn't ready to move"];
        }
        $dir = (string) self::serverDir($id);
        $files = [];
        $dirs = [];
        try{
            $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
            foreach($items as $item){
                if($item->isLink()){
                    continue;
                }
                $path = str_replace("\\", "/", substr($item->getPathname(), strlen($dir) + 1));
                if($path === self::MOVE_LOCK_FILE){
                    continue;
                }
                if($item->isDir()){
                    $dirs[] = $path;
                }
                elseif($item->isFile()){
                    $files[] = [$path, (int) $item->getSize(), (int) $item->getMTime()];
                }
            }
        }
        catch(Throwable $e){
            return ['success' => false, 'error' => "Server " . $id . "'s files couldn't be listed: " . $e->getMessage()];
        }
        $mainServers = settings::read('mainServers');
        return [
            'success' => true, 'error' => "", 'files' => $files, 'dirs' => $dirs,
            'backupState' => self::loadBackupState($id, true) ?: null,
            'mainServer' => is_array($mainServers) && in_array($id, $mainServers)
        ];
    }
    /**
     * A file in a folder from a path sent with a move, or null if the path could reach outside it.
     */
    private static function movePath(string $base, mixed $path):?string{
        if(!is_string($path) || $path === "" || str_contains($path, "\0")){
            return null;
        }
        $parts = preg_split('#[/\\\\]#', $path);
        foreach($parts as $part){
            if($part === "" || $part === "." || $part === ".." || str_contains($part, ":")){
                return null;
            }
        }
        return self::joinPath($base, ...$parts);
    }
    /**
     * Reads pieces of the server's files: items are [path, offset, length]. Returns 'pieces' => [[base64 data, md5]].
     * @internal
     */
    public static function moveRead(string $id, string $token, array $items):array{
        if(!self::moveLockMatches($id, $token)){
            return ['success' => false, 'error' => "Server " . $id . " isn't ready to move"];
        }
        $dir = (string) self::serverDir($id);
        $pieces = [];
        foreach($items as $item){
            [$path, $offset, $length] = is_array($item) ? array_pad(array_values($item), 3, null) : [null, null, null];
            $file = self::movePath($dir, $path);
            if($file === null || !is_int($offset) || !is_int($length) || $offset < 0 || $length < 0 || $length > self::MOVE_PIECE_BYTES){
                return ['success' => false, 'error' => "A bad piece was asked for"];
            }
            $handle = @fopen($file, "rb");
            if($handle === false){
                return ['success' => false, 'error' => $path . " couldn't be read"];
            }
            $data = "";
            if($length > 0 && fseek($handle, $offset) === 0){
                while(strlen($data) < $length && !feof($handle)){
                    $read = fread($handle, $length - strlen($data));
                    if($read === false || $read === ""){
                        break;
                    }
                    $data .= $read;
                }
            }
            fclose($handle);
            if(strlen($data) !== $length){
                return ['success' => false, 'error' => $path . " changed while it was being copied"];
            }
            $pieces[] = [base64_encode($data), md5($data)];
        }
        return ['success' => true, 'error' => "", 'pieces' => $pieces];
    }
    /**
     * Moves the copied server's folder out of the way, so this PC no longer has it. Returns whether it started with PHP-CLI (it no longer does here).
     * @internal
     */
    public static function moveDetach(string $id, string $token):array{
        if(!self::moveLockMatches($id, $token)){
            return ['success' => false, 'error' => "Server " . $id . " isn't ready to move"];
        }
        if((self::$serverStats[$id]['state'] ?? "stopped") !== "stopped"){
            return ['success' => false, 'error' => "Server " . $id . " isn't stopped"];
        }
        $out = self::moveFolder($token . "-out");
        if(!is_string($out) || file_exists($out) || !@rename((string) self::serverDir($id), $out)){
            return ['success' => false, 'error' => "Server " . $id . "'s folder couldn't be moved out of the way on " . self::thisPcName() . ", is a file in it open?"];
        }
        unset(self::$serverStats[$id], self::$localServerStats[$id], self::$serverPropertiesCache[$id], self::$consoleBuffers[$id]);

        $mainServers = settings::read('mainServers');
        $wasMain = is_array($mainServers) && in_array($id, $mainServers);
        if($wasMain){
            settings::set('mainServers', array_values(array_filter($mainServers, fn($mainId) => (string) $mainId !== $id)), true);
        }
        return ['success' => true, 'error' => "", 'mainServer' => $wasMain];
    }
    /**
     * Puts a server back after moveDetach(), when it couldn't be put in place on its new PC.
     * @internal
     */
    public static function moveReattach(string $id, string $token, bool $mainServer=false):array{
        $out = self::validMoveToken($token) ? self::moveFolder($token . "-out") : false;
        $serversDir = self::serverDir();
        if(!is_string($out) || !is_dir($out) || !is_string($serversDir) || preg_match('/^\d{3}$/', $id) !== 1){
            return ['success' => false, 'error' => "Its moved folder wasn't found"];
        }
        $target = self::joinPath($serversDir, $id);
        if(file_exists($target) || !@rename($out, $target)){
            return ['success' => false, 'error' => "Its folder couldn't be put back"];
        }
        @unlink(self::joinPath($target, self::MOVE_LOCK_FILE));
        if($mainServer){
            self::addMainServer($id);
        }
        return ['success' => true, 'error' => ""];
    }
    /**
     * Deletes a moved server's old folder, a bit at a time so the communicator keeps answering. Call it until 'done' is true.
     * Its backups are kept here, so there are always backups of it somewhere. Its new PC makes its new ones.
     * @internal
     */
    public static function moveCleanup(string $id, string $token):array{
        $out = self::validMoveToken($token) ? self::moveFolder($token . "-out") : false;
        if(!is_string($out) || preg_match('/^\d{3}$/', $id) !== 1){
            return ['success' => false, 'error' => "Invalid move"];
        }
        $deleted = is_dir($out) ? self::deleteSome($out, 1.5) : true;
        if($deleted === null){
            return ['success' => false, 'error' => "Its old folder (" . $out . ") couldn't all be deleted, is a file in it open?"];
        }
        if($deleted === false){
            return ['success' => true, 'error' => "", 'done' => false];
        }
        // Its backup state is left in its backups folder with its backups: the new PC has its own copy, or the same file when they share the folder.
        return ['success' => true, 'error' => "", 'done' => true];
    }

    // The steps on the PC a server moves to.
    /**
     * Gets ready to receive a server: a folder for it in the moving folder, with its folders.
     * @internal
     */
    public static function moveBegin(string $id, string $token, array $dirs, int $totalBytes):array{
        $serversDir = self::serverDir();
        $in = self::validMoveToken($token) ? self::moveFolder($token . "-in") : false;
        if(!is_string($in) || !is_string($serversDir) || preg_match('/^\d{3}$/', $id) !== 1){
            return ['success' => false, 'error' => "Invalid move"];
        }
        if(file_exists(self::joinPath($serversDir, $id))){
            return ['success' => false, 'error' => self::thisPcName() . " already has a server " . $id];
        }
        $free = @disk_free_space(dirname($in));
        if(is_float($free) && $free < $totalBytes + 536870912){
            return ['success' => false, 'error' => self::thisPcName() . " hasn't got enough free space: it needs " . self::bytesText($totalBytes + 536870912) . " and has " . self::bytesText((int) $free)];
        }
        if(!self::ensureDir($in)){
            return ['success' => false, 'error' => "A folder for it couldn't be made on " . self::thisPcName()];
        }
        foreach($dirs as $dir){
            $path = self::movePath($in, $dir);
            if($path === null || !self::ensureDir($path)){
                return ['success' => false, 'error' => "The folder " . (is_string($dir) ? $dir : "?") . " couldn't be made on " . self::thisPcName()];
            }
        }
        return ['success' => true, 'error' => ""];
    }
    /**
     * Writes pieces of the server's files: items are [path, offset, base64 data, md5, the file's size, its modified time].
     * @internal
     */
    public static function moveWrite(string $id, string $token, array $items):array{
        $in = self::validMoveToken($token) ? self::moveFolder($token . "-in") : false;
        if(!is_string($in) || !is_dir($in)){
            return ['success' => false, 'error' => "The move hasn't begun on " . self::thisPcName()];
        }
        @touch($in); // Shows it is still being written to, see moveTick()
        foreach($items as $item){
            [$path, $offset, $encoded, $md5, $size, $mtime] = is_array($item) ? array_pad(array_values($item), 6, null) : array_fill(0, 6, null);
            $file = self::movePath($in, $path);
            $data = is_string($encoded) ? base64_decode($encoded, true) : false;
            if($file === null || !is_int($offset) || $offset < 0 || !is_int($size) || $data === false){
                return ['success' => false, 'error' => "A bad piece was sent"];
            }
            if(md5($data) !== $md5){
                return ['success' => false, 'error' => "Part of " . $path . " was damaged on the way"];
            }
            if(!self::ensureDir(dirname($file))){
                return ['success' => false, 'error' => "The folder for " . $path . " couldn't be made on " . self::thisPcName()];
            }
            $handle = @fopen($file, "c+b");
            if($handle === false){
                return ['success' => false, 'error' => $path . " couldn't be written on " . self::thisPcName() . (str_contains(PHP_OS_FAMILY, "Windows") ? ", Windows may not allow its name" : "")];
            }
            $ok = ($offset > 0 || ftruncate($handle, 0)) && fseek($handle, $offset) === 0 && fwrite($handle, $data) === strlen($data);
            fclose($handle);
            if(!$ok){
                return ['success' => false, 'error' => $path . " couldn't be written on " . self::thisPcName() . ", is its disk full?"];
            }
            if($offset + strlen($data) >= $size && is_int($mtime)){
                @touch($file, $mtime);
            }
        }
        return ['success' => true, 'error' => ""];
    }
    /**
     * Puts the received server in place, once every file has arrived, with its automatic backup state.
     * @internal
     */
    public static function moveAttach(string $id, string $token, int $files, int $bytes, ?array $backupState, bool $mainServer):array{
        $in = self::validMoveToken($token) ? self::moveFolder($token . "-in") : false;
        $serversDir = self::serverDir();
        if(!is_string($in) || !is_dir($in) || !is_string($serversDir) || preg_match('/^\d{3}$/', $id) !== 1){
            return ['success' => false, 'error' => "The move hasn't begun on " . self::thisPcName()];
        }
        $gotFiles = 0;
        $gotBytes = 0;
        foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($in, FilesystemIterator::SKIP_DOTS)) as $item){
            if($item->isFile()){
                $gotFiles++;
                $gotBytes += (int) $item->getSize();
            }
        }
        if($gotFiles !== $files || $gotBytes !== $bytes){
            return ['success' => false, 'error' => "Only " . $gotFiles . " of " . $files . " files (" . self::bytesText($gotBytes) . " of " . self::bytesText($bytes) . ") arrived"];
        }
        $target = self::joinPath($serversDir, $id);
        if(file_exists($target)){
            return ['success' => false, 'error' => self::thisPcName() . " already has a server " . $id];
        }
        if(!@rename($in, $target)){
            return ['success' => false, 'error' => "The server couldn't be put in place on " . self::thisPcName()];
        }
        unset(self::$serverStats[$id], self::$localServerStats[$id], self::$serverPropertiesCache[$id], self::$consoleBuffers[$id]);
        foreach(is_array($backupState) ? $backupState : [] as $key => $value){
            if(in_array($key, ["lastSlot", "usedSinceBackup", "latest"], true)){
                self::setAutoBackupState($id, (string) $key, $value);
            }
        }
        if($mainServer){
            self::addMainServer($id);
        }
        return ['success' => true, 'error' => ""];
    }
    /**
     * Deletes what a failed move copied here, a bit at a time. Call it until 'done' is true.
     * @internal
     */
    public static function moveAbort(string $id, string $token):array{
        $in = self::validMoveToken($token) ? self::moveFolder($token . "-in") : false;
        if(!is_string($in)){
            return ['success' => false, 'error' => "Invalid move"];
        }
        $deleted = is_dir($in) ? self::deleteSome($in, 1.5) : true;
        if($deleted === null){
            return ['success' => false, 'error' => "The copied files (" . $in . ") couldn't all be deleted"];
        }
        return ['success' => true, 'error' => "", 'done' => $deleted];
    }
    /**
     * Deletes a folder for up to some seconds.
     *
     * @return bool|null True once it is gone, false if there is more to delete, null if something in it can't be deleted.
     */
    private static function deleteSome(string $dir, float $seconds):?bool{
        $until = microtime(true) + $seconds;
        try{
            $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach($items as $item){
                $path = $item->getPathname();
                if($item->isDir() && !$item->isLink()){
                    @rmdir($path);
                }
                else{
                    @unlink($path);
                }
                if(microtime(true) > $until){
                    return false;
                }
            }
        }
        catch(Throwable $e){
            mklog(2, "Failed to delete " . $dir . ": " . $e->getMessage());
            return null;
        }
        @rmdir($dir);
        return file_exists($dir) ? null : true;
    }
    private static function thisPcName():string{
        return class_exists('communicator') && is_string(communicator::getName()) ? communicator::getName() : "this PC";
    }
    private static function bytesText(int $bytes):string{
        return $bytes >= 1073741824 ? round($bytes / 1073741824, 1) . " GB" : round($bytes / 1048576) . " MB";
    }

    //Settings page
    /**
     * Describes the common settings (files/specialSettingsInfo.json, the entries with a label).
     */
    public static function specialSettingsInfo():array|false{
        return json::readFile('packages/mcservers/files/specialSettingsInfo.json');
    }
    /**
     * Where each common setting of a server is kept: mcservers itself, server.properties, or a special setting of its type (such as velocity.toml).
     *
     * @return array key => ['meta' => specialSettingsInfo() entry, 'kind' => "builtin", "property" or "special", 'property' => server.properties key, 'portOf' => true if it is the port part of bind].
     */
    private static function commonSettingSources(string $id, array $info):array{
        $meta = self::specialSettingsInfo();
        if(!is_array($meta)){
            return [];
        }
        // Servers made before a type had a special setting are given its mapping.
        $typeInfo = self::serverTypeInfo((string) ($info['version']['type'] ?? ""), (string) ($info['version']['version'] ?? ""), $info['version']['specialVersion'] ?? null);
        $special = array_replace(is_array($typeInfo['specialSettings'] ?? null) ? $typeInfo['specialSettings'] : [], is_array($info['specialSettings'] ?? null) ? $info['specialSettings'] : []);
        $hasProperties = ($info['spec']['hasPropertiesFile'] ?? false) === true;

        $sources = [];
        foreach($meta as $key => $setting){
            if(!is_array($setting) || !isset($setting['label'])){
                continue;
            }
            if(!empty($setting['builtin'])){
                $sources[$key] = ['meta' => $setting, 'kind' => "builtin"];
            }
            elseif($key === "port" && !$hasProperties && isset($special['bind'])){
                $sources[$key] = ['meta' => $setting, 'kind' => "special", 'special' => "bind", 'portOf' => true];
            }
            elseif(isset($special[$key]) && !($hasProperties && isset($setting['property']))){
                $sources[$key] = ['meta' => $setting, 'kind' => "special", 'special' => $key];
            }
            elseif($hasProperties && isset($setting['property'])){
                $sources[$key] = ['meta' => $setting, 'kind' => "property", 'property' => $setting['property']];
            }
        }
        if($special !== ($info['specialSettings'] ?? [])){
            $needed = array_filter($sources, fn($source) => $source['kind'] === "special");
            foreach($needed as $source){
                if(!isset($info['specialSettings'][$source['special']]) && isset($special[$source['special']])){
                    $info['specialSettings'][$source['special']] = $special[$source['special']];
                    self::setServerInfo($id, $info);
                }
            }
        }
        return $sources;
    }
    /**
     * Reads a value from server.properties as text, undoing Java's escapes such as §.
     */
    private static function unescapeProperty(string $value):string{
        // \uD83D\uDE00 style pairs make one character above U+FFFF.
        $value = (string) preg_replace_callback('/\\\\u([dD][89abAB][0-9a-fA-F]{2})\\\\u([dD][c-fC-F][0-9a-fA-F]{2})/', function($m){
            return self::utf8Char(0x10000 + ((hexdec($m[1]) - 0xD800) << 10) + (hexdec($m[2]) - 0xDC00));
        }, $value);
        return (string) preg_replace_callback('/\\\\(u([0-9a-fA-F]{4})|.)/s', function($m){
            if(isset($m[2]) && $m[2] !== ""){
                return self::utf8Char((int) hexdec($m[2]));
            }
            return match($m[1]){"n" => "\n", "t" => "\t", "r" => "\r", "f" => "\f", default => $m[1]};
        }, $value);
    }
    /**
     * A character as UTF-8 from its code point (without mbstring, which isn't always loaded).
     */
    private static function utf8Char(int $code):string{
        if($code < 0x80){
            return chr($code);
        }
        if($code < 0x800){
            return chr(0xC0 | ($code >> 6)) . chr(0x80 | ($code & 0x3F));
        }
        if($code < 0x10000){
            return chr(0xE0 | ($code >> 12)) . chr(0x80 | (($code >> 6) & 0x3F)) . chr(0x80 | ($code & 0x3F));
        }
        return chr(0xF0 | ($code >> 18)) . chr(0x80 | (($code >> 12) & 0x3F)) . chr(0x80 | (($code >> 6) & 0x3F)) . chr(0x80 | ($code & 0x3F));
    }
    /**
     * Escapes text for server.properties, writing anything outside plain ASCII as \uXXXX so every Minecraft version reads it the same.
     */
    private static function escapeProperty(string $value):string{
        $value = str_replace(["\\", "\n", "\r", "\t"], ["\\\\", "\\n", "\\r", "\\t"], $value);
        return (string) preg_replace_callback('/[^\x20-\x7E]/u', function($m){
            $bytes = array_values(unpack('C*', $m[0]));
            $count = count($bytes);
            $code = $count === 1 ? $bytes[0] : ($count === 2 ? (($bytes[0] & 0x1F) << 6) | ($bytes[1] & 0x3F)
                : ($count === 3 ? (($bytes[0] & 0x0F) << 12) | (($bytes[1] & 0x3F) << 6) | ($bytes[2] & 0x3F)
                : (($bytes[0] & 0x07) << 18) | (($bytes[1] & 0x3F) << 12) | (($bytes[2] & 0x3F) << 6) | ($bytes[3] & 0x3F)));
            if($code >= 0x10000){
                $code -= 0x10000;
                return sprintf("\\u%04X\\u%04X", 0xD800 | ($code >> 10), 0xDC00 | ($code & 0x3FF));
            }
            return sprintf("\\u%04X", $code);
        }, $value);
    }
    /**
     * The settings for the website's Settings page, with their current values.
     *
     * @param string $id The server's id.
     * @return array|false ['settings' => a list of ['key', 'label', 'group' ("general", "world" or "players"), 'type' ("string", "integer", "boolean" or "select"),
     *                     'value', 'default', 'options' (for select: a list of [value, label]), 'min', 'max', 'unit', 'desc', 'restart'],
     *                     'missing' => why some couldn't be read (such as server.properties not being made yet), or null, 'worlds' => the world folders the server has].
     */
    public static function commonSettings(string $id):array|false{
        $info = self::validateId($id, false) ? self::serverInfo($id) : false;
        $dir = is_array($info) ? self::serverDir($id) : false;
        if(!is_array($info) || !is_string($dir)){
            return false;
        }
        $sources = self::commonSettingSources($id, $info);
        $properties = ($info['spec']['hasPropertiesFile'] ?? false) === true ? self::parseServerPropertiesFile($id) : false;
        $propertiesInfo = self::serverPropertiesFileInfo();
        $missing = null;

        $settings = [];
        foreach($sources as $key => $source){
            $meta = $source['meta'];
            $value = null;
            if($source['kind'] === "builtin"){
                $value = $key === "name" ? (string) ($info['name'] ?? "") : (int) ($info['run']['maxMem'] ?? 0);
            }
            elseif($source['kind'] === "property"){
                if(!is_array($properties)){
                    $missing = "Some settings are in server.properties, which is made the first time the server starts.";
                    continue;
                }
                if(!array_key_exists($source['property'], $properties)){
                    continue; // Such as simulation-distance on versions before 1.18
                }
                $value = self::unescapeProperty((string) $properties[$source['property']]);
            }
            else{
                $value = self::specialSetting($id, $source['special'], "read");
                if($value === null){
                    $missing = "Some settings are in files made the first time the server starts.";
                    continue;
                }
                if(!empty($source['portOf'])){
                    $value = preg_match('/:(\d+)$/', (string) $value, $m) === 1 ? (int) $m[1] : null;
                }
            }

            $type = (string) ($meta['type'] ?? "string");
            if($type === "integer"){
                $value = is_numeric($value) ? (int) $value : $value;
            }
            elseif($type === "boolean"){
                $value = $value === true || $value === "true";
            }
            $setting = [
                'key' => $key,
                'label' => (string) $meta['label'],
                'group' => (string) ($meta['group'] ?? "general"),
                'type' => $type,
                'value' => $value,
                'default' => $meta['default'] ?? (isset($source['property']) ? ($propertiesInfo[$source['property']]['default'] ?? null) : null),
                'min' => $meta['min'] ?? null,
                'max' => $meta['max'] ?? null,
                'maxLength' => $meta['maxLength'] ?? null,
                'unit' => $meta['unit'] ?? null,
                'desc' => (string) ($meta['desc'] ?? ""),
                'restart' => !empty($meta['restart']),
                'options' => null
            ];
            if($type === "select"){
                $names = array_values((array) ($meta['options'] ?? []));
                // Older versions (before 1.13) use numbers for these.
                $numeric = is_string($value) && ctype_digit($value);
                $setting['options'] = array_map(fn($index, $name) => [$numeric ? (string) $index : $name, ucfirst($name)], array_keys($names), $names);
            }
            $settings[] = $setting;
        }

        $worlds = [];
        foreach(glob(self::joinPath($dir, "*", "level.dat")) ?: [] as $levelFile){
            $worlds[] = basename(dirname($levelFile));
        }
        sort($worlds);

        return ['settings' => $settings, 'missing' => $missing, 'worlds' => $worlds];
    }
    /**
     * Changes common settings, see commonSettings(). The manager's setSettings action also tells running servers and proxies.
     *
     * @param string $id The server's id.
     * @param array $changes key => new value.
     * @return array ['success' => bool, 'error' => string, 'changed' => keys that changed, 'restartNeeded' => whether a running server needs a restart for them, 'proxies' => ids of proxies given a new port].
     */
    public static function setCommonSettings(string $id, array $changes):array{
        $fail = fn(string $error) => ['success' => false, 'error' => $error, 'changed' => [], 'restartNeeded' => false, 'proxies' => []];
        $current = self::commonSettings($id);
        $info = is_array($current) ? self::serverInfo($id) : false;
        if(!is_array($current) || !is_array($info)){
            return $fail("Server " . $id . " couldn't be read");
        }
        $sources = self::commonSettingSources($id, $info);
        $settings = [];
        foreach($current['settings'] as $setting){
            $settings[$setting['key']] = $setting;
        }

        // Check everything first, so nothing is half saved.
        $values = [];
        foreach($changes as $key => $value){
            $setting = $settings[$key] ?? null;
            if($setting === null){
                return $fail("\"" . $key . "\" isn't a setting this server has");
            }
            $label = $setting['label'];
            if($setting['type'] === "integer"){
                if(is_string($value) && preg_match('/^-?\d+$/', trim($value)) === 1){
                    $value = (int) trim($value);
                }
                if(!is_int($value) || ($setting['min'] !== null && $value < $setting['min']) || ($setting['max'] !== null && $value > $setting['max'])){
                    return $fail($label . " must be a whole number" . ($setting['min'] !== null ? " from " . $setting['min'] . " to " . $setting['max'] : ""));
                }
            }
            elseif($setting['type'] === "boolean"){
                if(!is_bool($value)){
                    return $fail($label . " must be on or off");
                }
            }
            elseif($setting['type'] === "select"){
                if(!in_array($value, array_column($setting['options'], 0), true)){
                    return $fail($label . " must be one of " . implode(", ", array_column($setting['options'], 1)));
                }
            }
            else{
                if(!is_string($value) || preg_match('//u', $value) !== 1 || ($setting['maxLength'] !== null && preg_match_all('/./us', $value) > $setting['maxLength'])){
                    return $fail($label . " must be text of at most " . $setting['maxLength'] . " characters");
                }
                if(preg_match('/[\x00-\x09\x0B-\x1F\x7F]/', $value) === 1){
                    return $fail($label . " can't contain control characters");
                }
            }
            if($value === $setting['value']){
                continue;
            }
            $values[$key] = $value;
        }

        if(isset($values['name']) && trim($values['name']) === ""){
            return $fail("The server name can't be empty");
        }
        if(isset($values['worldName'])){
            $world = $values['worldName'];
            if(trim($world) === "" || $world === "." || $world === ".." || preg_match('/[\/\\\\:*?"<>|\n]/', $world) === 1){
                return $fail("The world name must be a folder name, without / \\ : * ? \" < > |");
            }
        }
        if(isset($values['maxMem']) && (int) ($info['run']['minMem'] ?? 0) > $values['maxMem']){
            return $fail("The memory can't be less than the server's minimum memory (" . $info['run']['minMem'] . " MB)");
        }
        $proxies = [];
        if(isset($values['port'])){
            $port = $values['port'];
            foreach(self::allServers() ?: [] as $otherId){
                $otherId = (string) $otherId;
                if($otherId !== $id && self::serverPort($otherId) === $port){
                    return $fail("Port " . $port . " is already used by server " . $otherId);
                }
            }
            $properties = self::parseServerPropertiesFile($id);
            if(is_array($properties) && (string) ($properties['rcon.port'] ?? "") === (string) $port){
                return $fail("Port " . $port . " is this server's RCON port");
            }
            // Proxies that send players to this server are given its new port after it changes.
            foreach(self::allServers() ?: [] as $proxyId){
                $proxyId = (string) $proxyId;
                if($proxyId !== $id && self::isProxy($proxyId)){
                    $routes = self::proxyRoutes($proxyId);
                    if(is_array($routes) && in_array($id, array_map('strval', array_filter($routes['serverIds'], 'is_string')), true)){
                        $proxies[] = $proxyId;
                    }
                }
            }
        }
        if($values === []){
            return ['success' => true, 'error' => "", 'changed' => [], 'restartNeeded' => false, 'proxies' => []];
        }

        $propertyEdits = [];
        foreach($values as $key => $value){
            $source = $sources[$key];
            if($source['kind'] === "builtin"){
                if($key === "name"){
                    $info['name'] = trim($value);
                }
                else{
                    $info['run']['maxMem'] = $value;
                }
            }
            elseif($source['kind'] === "property"){
                $propertyEdits[$source['property']] = is_bool($value) ? ($value ? "true" : "false") : self::escapeProperty((string) $value);
            }
            else{
                if(!empty($source['portOf'])){
                    $bind = (string) self::specialSetting($id, "bind", "read");
                    $host = preg_match('/^(.*):\d+$/', $bind, $m) === 1 ? $m[1] : "0.0.0.0";
                    $value = $host . ":" . $value;
                }
                if(!self::specialSetting($id, $source['special'], "write", $value, true)){
                    return $fail("Failed to save " . $settings[$key]['label']);
                }
            }
        }
        if(isset($values['name']) || isset($values['maxMem'])){
            if(!self::setServerInfo($id, $info)){
                return $fail("Failed to save mcserversInfo.json");
            }
        }
        if($propertyEdits !== [] && !self::editServerPropertiesFile($id, $propertyEdits)){
            return $fail("Failed to save server.properties");
        }

        $updatedProxies = [];
        foreach($proxies as $proxyId){
            $result = self::proxyFix($proxyId, "proxyAddresses");
            if(!empty($result['success'])){
                $updatedProxies[] = $proxyId;
            }
            else{
                mklog(2, "Failed to give proxy " . $proxyId . " the new port of server " . $id . ": " . ($result['error'] ?? ""));
            }
        }

        $restartNeeded = false;
        foreach(array_keys($values) as $key){
            if($settings[$key]['restart']){
                $restartNeeded = true;
            }
        }
        return ['success' => true, 'error' => "", 'changed' => array_keys($values), 'restartNeeded' => $restartNeeded, 'proxies' => $updatedProxies];
    }

    //Memory
    private static $systemMemoryCache = null;
    private static $kernel32Memory = null;
    /**
     * The memory of the computer running the servers.
     *
     * @return array|null ['total' => MB, 'available' => MB that programs can still use], or null if it can't be read.
     */
    public static function systemMemory():?array{
        if(self::$systemMemoryCache !== null && microtime(true) - self::$systemMemoryCache['time'] < 2){
            return self::$systemMemoryCache['memory'];
        }
        $memory = null;
        if(PHP_OS_FAMILY === "Windows"){
            $memory = self::windowsMemory();
        }
        else{
            $info = @file_get_contents("/proc/meminfo");
            if(is_string($info) && preg_match('/^MemTotal:\s+(\d+)/m', $info, $total) === 1){
                $available = preg_match('/^MemAvailable:\s+(\d+)/m', $info, $m) === 1 ? (int) $m[1] : null;
                if($available === null){
                    // Linux before 3.14 has no MemAvailable.
                    preg_match_all('/^(MemFree|Buffers|Cached):\s+(\d+)/m', $info, $parts);
                    $available = array_sum(array_map('intval', $parts[2]));
                }
                $memory = ['total' => intdiv((int) $total[1], 1024), 'available' => intdiv($available, 1024)];
            }
        }
        self::$systemMemoryCache = ['time' => microtime(true), 'memory' => $memory];
        return $memory;
    }
    private static $memoryProblem = null;
    private static $windowsMemoryMethod = null;
    private static $memoryComWmi = null;
    /**
     * The memory on Windows, trying each way of reading it until one works, then sticking with that one:
     * ffi (fastest, needs extension=ffi in php.ini), com (needs extension=com_dotnet), PowerShell, then WMIC.
     * PowerShell and WMIC take around a second, so their results are kept for 10 seconds, and when nothing works it isn't tried again for a minute.
     */
    private static function windowsMemory():?array{
        static $slowCache = null;
        if($slowCache !== null && microtime(true) < $slowCache['until']){
            return $slowCache['memory'];
        }
        $methods = self::$windowsMemoryMethod !== null ? [self::$windowsMemoryMethod] : ["ffi", "com", "powershell", "wmic"];
        $problems = [];
        foreach($methods as $method){
            $result = self::windowsMemoryBy($method);
            if(is_array($result)){
                if(self::$windowsMemoryMethod !== $method){
                    self::$windowsMemoryMethod = $method;
                    if($method !== "ffi"){
                        mklog(1, "Reading the computer's memory with " . $method . (in_array($method, ["powershell", "wmic"], true) ? ", which is slow. Adding extension=ffi to php.ini makes it fast" : "") . ($problems !== [] ? " (" . implode("; ", $problems) . ")" : ""));
                    }
                }
                self::$memoryProblem = null;
                if(in_array($method, ["powershell", "wmic"], true)){
                    $slowCache = ['until' => microtime(true) + 10, 'memory' => $result];
                }
                return $result;
            }
            $problems[] = $method . ": " . $result;
        }
        if(self::$windowsMemoryMethod !== null){
            // The way that worked has stopped working, so every way is tried again next time.
            self::$windowsMemoryMethod = null;
        }
        $problem = implode("; ", $problems);
        if(self::$memoryProblem !== $problem){
            mklog(2, "The computer's memory couldn't be read: " . $problem);
        }
        self::$memoryProblem = $problem;
        $slowCache = ['until' => microtime(true) + 60, 'memory' => null];
        return null;
    }
    /**
     * Reads the memory on Windows one way.
     *
     * @return array|string ['total' => MB, 'available' => MB], or why it didn't work.
     */
    private static function windowsMemoryBy(string $method):array|string{
        $fromKb = fn($total, $free) => is_numeric($total) && is_numeric($free) && (int) $total > 0 ? ['total' => intdiv((int) $total, 1024), 'available' => intdiv((int) $free, 1024)] : "it gave " . var_export($total, true) . " and " . var_export($free, true);
        try{
            if($method === "ffi"){
                if(!extension_loaded('ffi')){
                    return "the ffi extension isn't on (extension=ffi in php.ini)";
                }
                if(PHP_INT_SIZE !== 8){
                    return "PHP is 32-bit";
                }
                if(self::$kernel32Memory === null){
                    self::$kernel32Memory = FFI::cdef('
                        typedef struct {
                            uint32_t dwLength; uint32_t dwMemoryLoad;
                            uint64_t ullTotalPhys; uint64_t ullAvailPhys; uint64_t ullTotalPageFile; uint64_t ullAvailPageFile;
                            uint64_t ullTotalVirtual; uint64_t ullAvailVirtual; uint64_t ullAvailExtendedVirtual;
                        } MEMORYSTATUSEX;
                        int GlobalMemoryStatusEx(MEMORYSTATUSEX* buffer);
                    ', 'kernel32.dll');
                }
                $status = self::$kernel32Memory->new('MEMORYSTATUSEX');
                $status->dwLength = FFI::sizeof($status);
                if(!self::$kernel32Memory->GlobalMemoryStatusEx(FFI::addr($status))){
                    return "GlobalMemoryStatusEx failed";
                }
                return ['total' => intdiv((int) $status->ullTotalPhys, 1048576), 'available' => intdiv((int) $status->ullAvailPhys, 1048576)];
            }
            if($method === "com"){
                if(!class_exists('COM')){
                    return "the com_dotnet extension isn't on (extension=com_dotnet in php.ini)";
                }
                self::$memoryComWmi ??= new COM('winmgmts:{impersonationLevel=impersonate}!\\\\.\\root\\cimv2');
                foreach(self::$memoryComWmi->ExecQuery('SELECT TotalVisibleMemorySize, FreePhysicalMemory FROM Win32_OperatingSystem') as $os){
                    return $fromKb($os->TotalVisibleMemorySize, $os->FreePhysicalMemory);
                }
                return "WMI gave nothing";
            }
            if($method === "powershell"){
                // Through WMI, or .NET if WMI doesn't work. Sent encoded so no quoting can get in the way.
                $script = 'try{ $o = Get-CimInstance Win32_OperatingSystem -ErrorAction Stop; "$($o.TotalVisibleMemorySize) $($o.FreePhysicalMemory)" }'
                    . ' catch{ Add-Type -AssemblyName Microsoft.VisualBasic; $c = New-Object Microsoft.VisualBasic.Devices.ComputerInfo; "$([math]::Floor($c.TotalPhysicalMemory / 1024)) $([math]::Floor($c.AvailablePhysicalMemory / 1024))" }';
                $encoded = base64_encode(implode("", array_map(fn($char) => $char . "\0", str_split($script))));
                $root = getenv("SystemRoot");
                $powershell = is_string($root) && is_file($root . "\\System32\\WindowsPowerShell\\v1.0\\powershell.exe") ? $root . "\\System32\\WindowsPowerShell\\v1.0\\powershell.exe" : "powershell";
                $out = [];
                $code = null;
                exec(cmd::arg($powershell) . ' -NoProfile -NonInteractive -EncodedCommand ' . $encoded . ' 2>&1', $out, $code);
                foreach($out as $line){
                    if(preg_match('/^\s*(\d+)\s+(\d+)\s*$/', $line, $m) === 1){
                        return $fromKb($m[1], $m[2]);
                    }
                }
                return "exit code " . var_export($code, true) . ", output: " . substr(trim(implode(" ", $out)), 0, 300);
            }
            if($method === "wmic"){
                // Windows Server 2025 and newer Windows 11 don't have WMIC unless it is added as an optional feature.
                $root = getenv("SystemRoot");
                $wmic = is_string($root) ? $root . "\\System32\\wbem\\WMIC.exe" : "";
                if($wmic === "" || !is_file($wmic)){
                    return "WMIC isn't installed";
                }
                $out = [];
                exec(cmd::arg($wmic) . ' OS get FreePhysicalMemory,TotalVisibleMemorySize /value 2>&1', $out, $code);
                $text = implode("\n", $out);
                preg_match('/TotalVisibleMemorySize=(\d+)/', $text, $total);
                preg_match('/FreePhysicalMemory=(\d+)/', $text, $free);
                return isset($total[1], $free[1]) ? $fromKb($total[1], $free[1]) : "exit code " . var_export($code, true) . ", output: " . substr(trim($text), 0, 300);
            }
        }
        catch(Throwable $e){
            if($method === "com"){
                self::$memoryComWmi = null;
            }
            return get_class($e) . ": " . $e->getMessage();
        }
        return "unknown way";
    }
    /**
     * Tries every way of reading the computer's memory and says how each went, for finding out why it can't be read.
     * Run it in PHP-CLI with: mcservers::memoryDiagnostics()
     */
    public static function memoryDiagnostics():array{
        $results = [
            'os' => PHP_OS_FAMILY . " " . php_uname('r') . " " . php_uname('v'),
            'php' => PHP_VERSION . " " . (PHP_INT_SIZE * 8) . "-bit " . PHP_SAPI,
            'php.ini' => php_ini_loaded_file(),
            'ffi.enable' => ini_get('ffi.enable'),
            'methodInUse' => self::$windowsMemoryMethod,
            'lastProblem' => self::$memoryProblem
        ];
        if(PHP_OS_FAMILY === "Windows"){
            foreach(["ffi", "com", "powershell", "wmic"] as $method){
                $start = microtime(true);
                $result = self::windowsMemoryBy($method);
                $results[$method] = (is_array($result) ? "works: " . $result['total'] . " MB, " . $result['available'] . " MB available" : "doesn't work: " . $result) . " (" . round((microtime(true) - $start) * 1000) . " ms)";
            }
        }
        else{
            $results['linux'] = self::systemMemory();
        }
        return $results;
    }
    /**
     * How the computer's memory is used, for the website's server list.
     *
     * @return array ['total', 'available', 'servers' (MB used by all running servers), 'other' (MB used by everything else), 'perServer' => id => MB], all null if the computer's memory can't be read.
     */
    public static function memoryOverview():array{
        static $cache = null;
        if($cache !== null && microtime(true) - $cache['time'] < 2){
            return $cache['overview'];
        }
        $perServer = [];
        foreach(self::$serverStats as $serverId => $stats){
            if(($stats['state'] ?? "stopped") !== "stopped" && is_numeric($stats['pid'] ?? null)){
                $used = sysenv::processMemory((int) $stats['pid']);
                if($used !== null){
                    $perServer[(string) $serverId] = $used;
                }
            }
        }
        $memory = self::systemMemory();
        $servers = array_sum($perServer);
        $overview = [
            'total' => $memory['total'] ?? null,
            'available' => $memory['available'] ?? null,
            'servers' => $servers,
            'other' => $memory === null ? null : max(0, $memory['total'] - $memory['available'] - $servers),
            'perServer' => $perServer,
            'problem' => $memory === null ? (self::$memoryProblem ?? "unknown") : null
        ];
        $cache = ['time' => microtime(true), 'overview' => $overview];
        return $overview;
    }

    //Whitelists
    /**
     * The whitelist file mcservers manages for a server: whitelist.json for Minecraft servers,
     * or the Global Whitelist plugin's whitelist.json for a Velocity proxy that has it.
     *
     * @return array|false ['kind' => "server" or "globalwhitelist", 'file' => the whitelist file, 'config' => the file with its on/off setting], or false if the server has no whitelist mcservers can manage.
     */
    private static function whitelistFiles(string $id):array|false{
        $info = self::serverInfo($id);
        $dir = self::serverDir($id);
        if(!is_array($info) || !is_string($dir)){
            return false;
        }
        if(($info['spec']['hasPropertiesFile'] ?? false) === true){
            return ['kind' => "server", 'file' => self::joinPath($dir, "whitelist.json"), 'config' => self::joinPath($dir, "server.properties")];
        }
        if(($info['version']['type'] ?? null) === "velocity"){
            $pluginDir = self::joinPath($dir, "plugins", "global-whitelist");
            $hasPlugin = is_dir($pluginDir) || (bool) array_filter(glob(self::joinPath($dir, "plugins", "*.jar")) ?: [], fn($f) => preg_match('/^global[-_ ]?whitelist/i', basename($f)) === 1);
            if($hasPlugin){
                return ['kind' => "globalwhitelist", 'file' => self::joinPath($pluginDir, "whitelist.json"), 'config' => self::joinPath($pluginDir, "config.properties")];
            }
        }
        return false;
    }
    /**
     * A UUID with dashes and in lower case, or null if it isn't one.
     */
    public static function normalUuid(string $uuid):?string{
        $hex = strtolower(str_replace("-", "", trim($uuid)));
        if(preg_match('/^[0-9a-f]{32}$/', $hex) !== 1){
            return null;
        }
        return substr($hex, 0, 8) . "-" . substr($hex, 8, 4) . "-" . substr($hex, 12, 4) . "-" . substr($hex, 16, 4) . "-" . substr($hex, 20);
    }
    /**
     * Whether a UUID belongs to a real (Mojang/Microsoft) account. Servers in offline mode make up version 3 UUIDs from the player's name instead.
     */
    public static function isAccountUuid(string $uuid):bool{
        $uuid = self::normalUuid($uuid);
        return $uuid !== null && $uuid[14] === "4";
    }
    /**
     * Sets values in a Java .properties style file, changing only their lines (or adding them at the end).
     */
    private static function editPropertiesFile(string $file, array $edits):bool{
        $text = @file_get_contents($file);
        if(!is_string($text)){
            $text = "";
        }
        $eol = str_contains($text, "\r\n") ? "\r\n" : "\n";
        $lines = $text === "" ? [] : preg_split('/\r?\n/', rtrim($text, "\r\n"));
        foreach($edits as $key => $value){
            $value = is_bool($value) ? ($value ? "true" : "false") : (string) $value;
            $found = false;
            foreach($lines as $i => $line){
                if(preg_match('/^\s*' . preg_quote((string) $key, '/') . '\s*=/', $line) === 1){
                    $lines[$i] = $key . "=" . $value;
                    $found = true;
                }
            }
            if(!$found){
                $lines[] = $key . "=" . $value;
            }
        }
        return self::writeFileSafely($file, implode($eol, $lines) . $eol);
    }
    /**
     * Reads a server's whitelist.
     *
     * @param string $id The server's id.
     * @return array|false False if the server has no whitelist mcservers can manage, otherwise:
     * - kind: "server" (whitelist.json and server.properties) or "globalwhitelist" (a Velocity proxy with the Global Whitelist plugin).
     * - enabled: whether the whitelist is on (white-list), null if its settings file isn't there yet (a server that hasn't been started).
     * - enforced: whether players are kicked when they are removed from it (enforce-whitelist), null if unknown.
     * - players: a list of ['uuid', 'name'], sorted by name.
     */
    public static function whitelistInfo(string $id):array|false{
        if(!self::validateId($id, false)){
            return false;
        }
        $files = self::whitelistFiles($id);
        if($files === false){
            return false;
        }

        $players = [];
        $list = is_file($files['file']) ? json_decode((string) @file_get_contents($files['file']), true) : [];
        foreach(is_array($list) ? $list : [] as $entry){
            $uuid = is_array($entry) && is_string($entry['uuid'] ?? null) ? self::normalUuid($entry['uuid']) : null;
            if($uuid !== null){
                $players[] = ['uuid' => $uuid, 'name' => is_string($entry['name'] ?? null) ? $entry['name'] : ""];
            }
        }
        usort($players, fn($a, $b) => strcasecmp($a['name'], $b['name']));

        $settings = is_file($files['config']) ? self::readPropertiesFile($files['config']) : false;
        return [
            'kind' => $files['kind'],
            // A missing setting is off, as it is for Minecraft and the plugin.
            'enabled' => is_array($settings) ? ($settings['white-list'] ?? "false") === "true" : null,
            'enforced' => is_array($settings) ? ($settings['enforce-whitelist'] ?? "false") === "true" : null,
            'players' => $players
        ];
    }
    /**
     * The whitelists of every server that has one mcservers can manage.
     *
     * @return array id => whitelistInfo() plus 'name' and 'type'.
     */
    public static function whitelists():array{
        $all = [];
        foreach(self::allServers() ?: [] as $id){
            $id = (string) $id;
            $whitelist = self::whitelistInfo($id);
            if($whitelist === false){
                continue;
            }
            $info = self::serverInfo($id);
            $whitelist['name'] = (string) ($info['name'] ?? "Server " . $id);
            $whitelist['type'] = (string) ($info['version']['type'] ?? "unknown");
            $all[$id] = $whitelist;
        }
        return $all;
    }
    /**
     * Adds and removes players from a server's whitelist file. A running server needs its whitelist reloading to use it, the whitelistSet manager action does that.
     *
     * @param string $id The server's id.
     * @param array $add A list of ['uuid' => ..., 'name' => ...] to add (a player already on it gets their name updated).
     * @param array $remove A list of UUIDs to remove.
     * @return array ['success' => bool, 'error' => string, 'changed' => bool].
     */
    public static function editWhitelist(string $id, array $add=[], array $remove=[]):array{
        $files = self::validateId($id, false) ? self::whitelistFiles($id) : false;
        if($files === false){
            return ['success' => false, 'error' => "Server " . $id . " has no whitelist mcservers can change", 'changed' => false];
        }

        $entries = [];
        if(is_file($files['file'])){
            $list = json_decode((string) @file_get_contents($files['file']), true);
            if(!is_array($list)){
                return ['success' => false, 'error' => "The whitelist of server " . $id . " couldn't be read", 'changed' => false];
            }
            foreach($list as $entry){
                $uuid = is_array($entry) && is_string($entry['uuid'] ?? null) ? self::normalUuid($entry['uuid']) : null;
                if($uuid !== null){
                    $entries[$uuid] = ['uuid' => $uuid, 'name' => is_string($entry['name'] ?? null) ? $entry['name'] : ""];
                }
            }
        }
        $before = $entries;

        foreach($remove as $uuid){
            $uuid = is_string($uuid) ? self::normalUuid($uuid) : null;
            if($uuid !== null){
                unset($entries[$uuid]);
            }
        }
        foreach($add as $player){
            $uuid = is_array($player) && is_string($player['uuid'] ?? null) ? self::normalUuid($player['uuid']) : null;
            $name = is_array($player) && is_string($player['name'] ?? null) ? $player['name'] : "";
            if($uuid === null || preg_match('/^[A-Za-z0-9_]{1,16}$/', $name) !== 1){
                return ['success' => false, 'error' => "A player to add needs a UUID and a valid name", 'changed' => false];
            }
            $entries[$uuid] = ['uuid' => $uuid, 'name' => $name];
        }

        if($entries === $before){
            return ['success' => true, 'error' => "", 'changed' => false];
        }
        if(!is_dir(dirname($files['file']))){
            @mkdir(dirname($files['file']), 0777, true);
        }
        $json = json_encode(array_values($entries), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if(!is_string($json) || !self::writeFileSafely($files['file'], $json)){
            return ['success' => false, 'error' => "Failed to save the whitelist of server " . $id, 'changed' => false];
        }
        return ['success' => true, 'error' => "", 'changed' => true];
    }
    /**
     * Turns a server's whitelist on or off in its settings file (white-list and enforce-whitelist).
     * A running server only notices after "whitelist on/off", the whitelistSet manager action does that.
     */
    public static function setWhitelistEnabled(string $id, bool $enabled):bool{
        $files = self::validateId($id, false) ? self::whitelistFiles($id) : false;
        if($files === false){
            return false;
        }
        $edits = ['white-list' => $enabled ? "true" : "false", 'enforce-whitelist' => $enabled ? "true" : "false"];
        if($files['kind'] === "server"){
            return is_file($files['config']) && self::editServerPropertiesFile($id, $edits);
        }
        if(!is_dir(dirname($files['config']))){
            @mkdir(dirname($files['config']), 0777, true);
        }
        return self::editPropertiesFile($files['config'], $edits);
    }
    /**
     * Finds a player's account, so they can be whitelisted with their real UUID.
     * Servers behind a proxy run with online-mode=false, so their own /whitelist add would use a made-up offline UUID for players who haven't joined them yet.
     *
     * @param string $player A player name or UUID.
     * @return array ['success' => bool, 'error' => string, 'uuid' => string, 'name' => string, 'source' => "mojang" or "usercache"].
     */
    public static function lookupPlayer(string $player):array{
        $player = trim($player);
        $uuid = self::normalUuid($player);
        if($uuid === null && preg_match('/^[A-Za-z0-9_]{1,16}$/', $player) !== 1){
            return ['success' => false, 'error' => "\"" . $player . "\" isn't a Minecraft name or UUID", 'uuid' => "", 'name' => "", 'source' => ""];
        }

        static $cache = [];
        $key = strtolower($uuid ?? $player);
        if(isset($cache[$key]) && time() - $cache[$key]['time'] < 600){
            return $cache[$key]['result'];
        }

        $urls = $uuid !== null
            ? ["https://sessionserver.mojang.com/session/minecraft/profile/" . str_replace("-", "", $uuid)]
            : ["https://api.mojang.com/users/profiles/minecraft/" . rawurlencode($player), "https://api.minecraftservices.com/minecraft/profile/lookup/name/" . rawurlencode($player)];

        $notFound = false;
        foreach($urls as $url){
            $context = stream_context_create(['http' => ['timeout' => 6, 'ignore_errors' => true, 'header' => "Accept: application/json\r\nUser-Agent: PHP-CLI mcservers\r\n"]]);
            $body = @file_get_contents($url, false, $context);
            $status = 0;
            $headers = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : ($http_response_header ?? []);
            foreach($headers as $header){
                if(preg_match('/^HTTP\/\S+\s+(\d{3})/', $header, $m) === 1){
                    $status = (int) $m[1];
                }
            }
            if($status === 200 && is_string($body)){
                $data = json_decode($body, true);
                $foundUuid = is_array($data) && is_string($data['id'] ?? null) ? self::normalUuid($data['id']) : null;
                if($foundUuid !== null && is_string($data['name'] ?? null)){
                    $result = ['success' => true, 'error' => "", 'uuid' => $foundUuid, 'name' => $data['name'], 'source' => "mojang"];
                    $cache[$key] = ['time' => time(), 'result' => $result];
                    return $result;
                }
            }
            if($status === 204 || $status === 404){
                $notFound = true;
                break;
            }
        }

        // Mojang couldn't be reached: a player who has joined any server in online mode, or through a proxy, is in its usercache.json with their real UUID.
        if(!$notFound){
            foreach(self::allServers() ?: [] as $id){
                $dir = self::serverDir((string) $id);
                $cacheFile = is_string($dir) ? self::joinPath($dir, "usercache.json") : "";
                $list = is_file($cacheFile) ? json_decode((string) @file_get_contents($cacheFile), true) : null;
                foreach(is_array($list) ? $list : [] as $entry){
                    $entryUuid = is_array($entry) && is_string($entry['uuid'] ?? null) ? self::normalUuid($entry['uuid']) : null;
                    if($entryUuid === null || !self::isAccountUuid($entryUuid) || !is_string($entry['name'] ?? null)){
                        continue;
                    }
                    if(($uuid !== null && $entryUuid === $uuid) || ($uuid === null && strcasecmp($entry['name'], $player) === 0)){
                        return ['success' => true, 'error' => "", 'uuid' => $entryUuid, 'name' => $entry['name'], 'source' => "usercache"];
                    }
                }
            }
        }

        $result = ['success' => false, 'error' => $notFound ? "There is no Minecraft account called " . $player : "Mojang's player lookup couldn't be reached, and " . $player . " hasn't joined any of the servers yet", 'uuid' => "", 'name' => "", 'source' => ""];
        if($notFound){
            $cache[$key] = ['time' => time(), 'result' => $result];
        }
        return $result;
    }
    //Proxies
    /**
     * Whether a server is a Velocity proxy, which sends players on to other servers depending on the address they connected with.
     */
    public static function isProxy(string $id):bool{
        $info = self::serverInfo($id);
        return is_array($info) && ($info['version']['type'] ?? null) === "velocity";
    }
    /**
     * The port a server listens on: server-port in server.properties, or the port of its bind setting (proxies), or 21 followed by its id.
     */
    public static function serverPort(string $id):int{
        $info = self::serverInfo($id);
        if(is_array($info) && ($info['spec']['hasPropertiesFile'] ?? false) === true){
            $properties = self::parseServerPropertiesFile($id);
            if(is_array($properties) && ctype_digit((string) ($properties['server-port'] ?? ""))){
                return (int) $properties['server-port'];
            }
        }
        if(is_array($info) && isset($info['specialSettings']['bind'])){
            $bind = self::specialSetting($id, "bind", "read");
            if(is_string($bind) && preg_match('/:(\d+)$/', $bind, $m) === 1){
                return (int) $m[1];
            }
        }
        return (int) ("21" . $id);
    }
    private static function proxyFile(string $proxyId, string $file):string|false{
        $dir = self::serverDir($proxyId);
        return is_string($dir) ? self::joinPath($dir, $file) : false;
    }
    /**
     * Reads a Velocity proxy's routes from its velocity.toml.
     *
     * @param string $proxyId The proxy's server id.
     * @return array|false False if it isn't a proxy or velocity.toml can't be read (it is made the first time the proxy starts), otherwise:
     * - bind: the address and port it listens on.
     * - servers: name => address, the servers the proxy knows (players can move between them with /server).
     * - serverIds: name => the mcservers server id it is, or null if it isn't one.
     * - routes: a list of ['hostname', 'servers' (names, tried in order), 'server' (the first), 'backup' (the second or null)], from forced-hosts.
     * - try: the server names players with any other address are sent to, tried in order, [] if they are turned away.
     * - default: the first of try, or null.
     *
     * @param array $remote Servers on other PCs, see setProxyRoutes(), so their s<id> entries are known as those servers.
     */
    public static function proxyRoutes(string $proxyId, array $remote=[]):array|false{
        if(!self::validateId($proxyId, false) || !self::isProxy($proxyId)){
            return false;
        }
        $file = self::proxyFile($proxyId, "velocity.toml");
        if(!is_string($file) || !is_file($file)){
            return false;
        }
        self::repairVelocityToml($proxyId);
        $config = toml::parseFile($file);
        if(!is_array($config)){
            return false;
        }

        $servers = [];
        foreach((is_array($config['servers'] ?? null) ? $config['servers'] : []) as $name => $address){
            if($name !== "try" && is_string($address)){
                $servers[(string) $name] = $address;
            }
        }
        $try = array_values(array_filter((array) ($config['servers']['try'] ?? []), 'is_string'));

        $routes = [];
        foreach((is_array($config['forced-hosts'] ?? null) ? $config['forced-hosts'] : []) as $hostname => $list){
            $list = array_values(array_filter((array) $list, 'is_string'));
            $routes[] = ['hostname' => (string) $hostname, 'servers' => $list, 'server' => $list[0] ?? null, 'backup' => $list[1] ?? null];
        }

        $serverIds = [];
        foreach($servers as $name => $address){
            $serverIds[$name] = self::proxyServerId($proxyId, $name, $address, $remote);
        }

        return [
            'bind' => (string) ($config['bind'] ?? ""),
            'servers' => $servers,
            'serverIds' => $serverIds,
            'routes' => $routes,
            'try' => $try,
            'default' => $try[0] ?? null
        ];
    }
    /**
     * Which mcservers server a proxy's server entry is: "s044" is server 044 (on this PC or another), otherwise one on this computer with the same port.
     */
    private static function proxyServerId(string $proxyId, string $name, string $address, array $remote=[]):?string{
        if(preg_match('/^s(\d{3})$/', $name, $m) === 1 && $m[1] !== $proxyId && (self::validateId($m[1], false) || isset($remote[$m[1]]))){
            return $m[1];
        }
        if(preg_match('/^(127\.0\.0\.1|localhost|\[::1\]):(\d+)$/', $address, $m) === 1){
            foreach(self::allServers() ?: [] as $id){
                $id = (string) $id;
                if($id !== $proxyId && !self::isProxy($id) && self::serverPort($id) === (int) $m[2]){
                    return $id;
                }
            }
        }
        return null;
    }
    /**
     * Sets a Velocity proxy's routes, only changing the [servers] and [forced-hosts] parts of its velocity.toml.
     * Servers used by a route are given server-ip=127.0.0.1, so players can only reach them through the proxy.
     * The proxy uses the new routes after "velocity reload", or when it next starts.
     *
     * @param string $proxyId The proxy's server id.
     * @param array $routes A list of ['hostname' => ..., 'servers' => [...]]. A server is an mcservers id like "044", or the name of a server already
     *                      in velocity.toml. Velocity tries them in order: a player goes to the next one if a server isn't running or turns them away (such as its whitelist).
     *                      ['hostname', 'server', 'backup'] is also accepted, the same as 'servers' => [server, backup].
     * @param array|string|null $default The servers players connecting with any other address go to, tried in order. [] or null turns them away.
     * @param array $keep Names of servers already in velocity.toml that no route uses, to keep (players can still reach them with /server).
     * @param array $remote Servers on other PCs the routes can use, given by the main PC: id => ['node', 'address' (host:port the proxy reaches it at,
     *                      null if its PC can't be reached, to keep the address velocity.toml has), 'proxy' (bool), 'whitelist' (bool)].
     *                      Their server-ip is set by the main PC, on their own PC.
     * @param array $serverIps The server-ip for servers on this PC that the routes use: "127.0.0.1" (the default) when only proxies on this PC use them,
     *                         "" when a proxy on another PC uses them too, null to leave it as it is.
     * @return array ['success' => bool, 'error' => string, 'serverIpChanged' => [ids of servers whose server-ip was set], 'usedIds' => [ids of the servers the proxy now uses]].
     */
    public static function setProxyRoutes(string $proxyId, array $routes, array|string|null $default, array $keep=[], array $remote=[], array $serverIps=[]):array{
        $current = self::proxyRoutes($proxyId, $remote);
        if($current === false){
            return ['success' => false, 'error' => "velocity.toml couldn't be read, start the proxy once to make it"];
        }

        $serversOut = [];
        $usedIds = [];
        $resolve = function(string $ref) use (&$serversOut, &$usedIds, $current, $proxyId, $remote):?string{
            $ref = trim($ref);
            if(preg_match('/^\d{3}$/', $ref) === 1){
                if($ref === $proxyId){
                    return null;
                }
                $name = "s" . $ref;
                if(self::validateId($ref, false)){
                    if(self::isProxy($ref)){
                        return null;
                    }
                    $serversOut[$name] = "127.0.0.1:" . self::serverPort($ref);
                }
                elseif(isset($remote[$ref]) && empty($remote[$ref]['proxy'])){
                    // On another PC: its address there, or the one velocity.toml already has if that PC can't be reached right now.
                    $address = is_string($remote[$ref]['address'] ?? null) ? $remote[$ref]['address'] : ($current['servers'][$name] ?? null);
                    if(!is_string($address)){
                        return null;
                    }
                    $serversOut[$name] = $address;
                }
                else{
                    return null;
                }
                $usedIds[$ref] = true;
                return $name;
            }
            if(isset($current['servers'][$ref])){
                $serversOut[$ref] = $current['servers'][$ref];
                if($current['serverIds'][$ref] !== null){
                    $usedIds[$current['serverIds'][$ref]] = true;
                }
                return $ref;
            }
            return null;
        };

        // A list of refs => a list of names without repeats, or an error message.
        $resolveList = function(array $refs, string $what) use ($resolve):array|string{
            $list = [];
            foreach($refs as $ref){
                if(!is_string($ref) || trim($ref) === ""){
                    continue;
                }
                $name = $resolve($ref);
                if($name === null){
                    return $what . " include \"" . trim($ref) . "\", which isn't a server this proxy can send players to";
                }
                if(!in_array($name, $list, true)){
                    $list[] = $name;
                }
            }
            return $list;
        };

        $forcedHosts = [];
        foreach($routes as $route){
            $hostname = strtolower(trim((string) ($route['hostname'] ?? "")));
            if(strlen($hostname) > 253 || preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*$/', $hostname) !== 1){
                return ['success' => false, 'error' => "\"" . $hostname . "\" isn't a valid hostname"];
            }
            if(isset($forcedHosts[$hostname])){
                return ['success' => false, 'error' => $hostname . " has more than one route"];
            }
            $refs = is_array($route['servers'] ?? null) ? $route['servers'] : [$route['server'] ?? "", $route['backup'] ?? ""];
            $list = $resolveList($refs, "The servers for " . $hostname);
            if(is_string($list)){
                return ['success' => false, 'error' => $list];
            }
            if($list === []){
                return ['success' => false, 'error' => $hostname . " has no server to send players to"];
            }
            $forcedHosts[$hostname] = $list;
        }

        $try = $resolveList(is_array($default) ? $default : [$default ?? ""], "The default servers");
        if(is_string($try)){
            return ['success' => false, 'error' => $try];
        }

        foreach($current['servers'] as $name => $address){
            if(!isset($serversOut[$name]) && in_array($name, $keep, true)){
                $serversOut[$name] = $address;
            }
        }

        $serverLines = ["# Written by mcservers: the servers players can be sent to, s<id> is mcservers server <id>. Players can also move between these with /server."];
        foreach($serversOut as $name => $address){
            $serverLines[] = self::tomlKey($name) . " = " . self::tomlString($address);
        }
        $serverLines[] = "# Where players connecting with an address that has no forced host go, tried in order, empty to turn them away.";
        $serverLines[] = "try = " . self::tomlArray($try);

        $hostLines = ["# Written by mcservers: the address a player connects with => the servers to send them to, tried in order (if one isn't running or turns them away)."];
        foreach($forcedHosts as $hostname => $list){
            $hostLines[] = self::tomlString($hostname) . " = " . self::tomlArray($list);
        }

        $file = self::proxyFile($proxyId, "velocity.toml");
        $text = @file_get_contents($file);
        if(!is_string($text)){
            return ['success' => false, 'error' => "Failed to read velocity.toml"];
        }
        $text = self::replaceTomlSection($text, "servers", $serverLines);
        $text = self::replaceTomlSection($text, "forced-hosts", $hostLines);
        if(!is_array(toml::parse($text))){
            return ['success' => false, 'error' => "The new velocity.toml couldn't be read back, nothing was changed"];
        }
        if(!self::writeFileSafely($file, $text)){
            return ['success' => false, 'error' => "Failed to save velocity.toml"];
        }

        // Only reachable through the proxy, as servers behind it don't check players' accounts themselves.
        // A server a proxy on another PC uses listens on the network instead, where the forwarding secret turns away players who connect to it directly.
        $changed = [];
        foreach(array_keys($usedIds) as $id){
            $id = (string) $id;
            $ip = array_key_exists($id, $serverIps) ? $serverIps[$id] : "127.0.0.1";
            if(!is_string($ip) || !self::validateId($id, false)){
                continue;
            }
            $properties = self::parseServerPropertiesFile($id);
            if(is_array($properties) && ($properties['server-ip'] ?? "") !== $ip){
                if(self::editServerPropertiesFile($id, ['server-ip' => $ip])){
                    $changed[] = $id;
                }
            }
        }

        return ['success' => true, 'error' => "", 'serverIpChanged' => $changed, 'usedIds' => array_map('strval', array_keys($usedIds))];
    }
    /**
     * Repairs a velocity.toml whose [forced-hosts] were saved as nested tables by toml 1.0.0, which wrote "lobby.example.com" = [...] without its quotes
     * (Velocity then won't start: "Invalid value of type class ...SynchronizedConfig in forced hosts!").
     *
     * @return array|null The hostnames that were repaired, [] if nothing needed repairing, null if it couldn't be read or saved.
     */
    public static function repairVelocityToml(string $proxyId):?array{
        $file = self::proxyFile($proxyId, "velocity.toml");
        if(!is_string($file) || !is_file($file)){
            return [];
        }
        $text = @file_get_contents($file);
        $config = is_string($text) ? toml::parse($text) : false;
        if(!is_array($config)){
            return null;
        }
        $hosts = $config['forced-hosts'] ?? [];
        if(!is_array($hosts)){
            return [];
        }

        $flat = [];
        $repaired = [];
        $walk = function(array $table, string $prefix) use (&$walk, &$flat, &$repaired):void{
            foreach($table as $name => $value){
                $hostname = $prefix === "" ? (string) $name : $prefix . "." . $name;
                if(is_array($value) && $value !== [] && !array_is_list($value)){
                    $walk($value, $hostname);
                }
                else{
                    $flat[$hostname] = array_values(array_filter((array) $value, 'is_string'));
                    if($prefix !== ""){
                        $repaired[] = $hostname;
                    }
                }
            }
        };
        $walk($hosts, "");
        if($repaired === []){
            return [];
        }

        $lines = ["# Configure your forced hosts here."];
        foreach($flat as $hostname => $list){
            $lines[] = self::tomlString($hostname) . " = " . self::tomlArray($list);
        }
        $newText = self::replaceTomlSection($text, "forced-hosts", $lines);
        if(!is_array(toml::parse($newText)) || !self::writeFileSafely($file, $newText)){
            return null;
        }
        return $repaired;
    }
    /**
     * Replaces the contents of a [section] of a TOML file's text, keeping everything else, including comments that belong to the next section.
     */
    private static function replaceTomlSection(string $text, string $section, array $bodyLines):string{
        $eol = str_contains($text, "\r\n") ? "\r\n" : "\n";
        $lines = preg_split('/\r?\n/', $text);
        $start = null;
        $end = count($lines);
        foreach($lines as $i => $line){
            $trimmed = trim($line);
            if($start === null){
                if($trimmed === "[" . $section . "]"){
                    $start = $i;
                }
            }
            elseif(preg_match('/^\[[^\[]/', $trimmed) === 1){
                $end = $i;
                break;
            }
        }

        $block = array_merge(["[" . $section . "]"], $bodyLines, [""]);
        if($start === null){
            return rtrim($text) . $eol . $eol . implode($eol, $block) . $eol;
        }

        // Comments just before the next section describe that section.
        while($end > $start + 1 && $end < count($lines) && (trim($lines[$end - 1]) === "" || str_starts_with(trim($lines[$end - 1]), "#"))){
            $end--;
        }
        // Exactly one blank line between this section and what follows, however many times it is rewritten.
        $after = array_slice($lines, $end);
        while($after !== [] && trim($after[0]) === ""){
            array_shift($after);
        }
        return implode($eol, array_merge(array_slice($lines, 0, $start), $block, $after));
    }
    private static function tomlString(string $value):string{
        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"';
    }
    private static function tomlKey(string $key):string{
        return preg_match('/^[A-Za-z0-9_-]+$/', $key) === 1 ? $key : self::tomlString($key);
    }
    private static function tomlArray(array $values):string{
        return "[" . implode(", ", array_map(fn($v) => self::tomlString((string) $v), $values)) . "]";
    }
    /**
     * Writes a file by writing a new one next to it and renaming it over, so it is never left half written.
     */
    private static function writeFileSafely(string $file, string $contents):bool{
        $temp = $file . ".mcservers-new";
        if(@file_put_contents($temp, $contents) !== strlen($contents)){
            self::$lastFileError = $temp . " couldn't be written (" . (error_get_last()['message'] ?? "unknown error") . ")";
            @unlink($temp);
            return false;
        }
        if(!@rename($temp, $file)){
            $renameError = error_get_last()['message'] ?? "unknown error";
            // Windows can refuse to rename over a file something has open (such as OneDrive while it uploads it), writing it directly is the next best thing.
            $written = @file_put_contents($file, $contents) === strlen($contents);
            if(!$written){
                self::$lastFileError = $file . " couldn't be replaced (" . $renameError . ") or written (" . (error_get_last()['message'] ?? "unknown error") . ")";
            }
            @unlink($temp);
            return $written;
        }
        return true;
    }
    /**
     * The servers on other PCs the main PC sent with a proxy action, see setProxyRoutes().
     */
    private static function proxyRemoteArg(mixed $extra):array{
        $remote = is_array($extra) && is_array($extra['remote'] ?? null) ? $extra['remote'] : [];
        return array_filter($remote, fn($server, $id) => preg_match('/^\d{3}$/', (string) $id) === 1 && is_array($server), ARRAY_FILTER_USE_BOTH);
    }
    /**
     * This PC's servers, as the main PC needs them for proxies on any PC.
     *
     * @return array id => ['port', 'proxy' (bool), 'whitelist' (whether it is on), 'uses' (for proxies: the ids of the servers in its velocity.toml)].
     */
    public static function proxyBackends():array{
        $backends = [];
        foreach(self::allServers() ?: [] as $id){
            $id = (string) $id;
            $isProxy = self::isProxy($id);
            $backend = ['port' => self::serverPort($id), 'proxy' => $isProxy, 'whitelist' => false, 'uses' => []];
            if($isProxy){
                $routes = self::proxyRoutes($id);
                $uses = [];
                foreach(is_array($routes) ? $routes['serverIds'] : [] as $name => $serverId){
                    if($serverId !== null){
                        $uses[] = (string) $serverId;
                    }
                    elseif(preg_match('/^s(\d{3})$/', (string) $name, $m) === 1 && $m[1] !== $id){
                        $uses[] = $m[1]; // On another PC
                    }
                }
                $backend['uses'] = array_values(array_unique($uses));
            }
            else{
                $whitelist = self::whitelistInfo($id);
                $backend['whitelist'] = is_array($whitelist) && $whitelist['enabled'] === true;
            }
            $backends[$id] = $backend;
        }
        return $backends;
    }
    /**
     * The proxy's modern forwarding secret, which servers behind it need too, or null if it hasn't got one.
     */
    private static function proxySecret(string $proxyId):?string{
        $file = self::proxyFile($proxyId, "velocity.toml");
        $config = is_string($file) && is_file($file) ? toml::parseFile($file) : null;
        $secretFile = is_array($config) && is_string($config['forwarding-secret-file'] ?? null) ? $config['forwarding-secret-file'] : "forwarding.secret";
        if($secretFile === "" || str_contains($secretFile, "..")){
            return null;
        }
        $secret = @file_get_contents(self::proxyFile($proxyId, $secretFile));
        return (is_string($secret) && trim($secret) !== "") ? trim($secret) : null;
    }
    /**
     * Checks a Velocity proxy and the servers its routes use are set up to work together.
     *
     * @param string $proxyId The proxy's server id.
     * @param array $startSettings Server id => proxyRelevantSettings() from when it started, for servers that are running, to spot changes that need a restart.
     * @param array $remote Servers on other PCs, see setProxyRoutes(). They are checked on their own PC by the main PC (see nodeProxy()),
     *                      here it is only checked whether this PC can connect to them.
     * @param array $serverIps The server-ip each server on this PC should have, see setProxyRoutes().
     * @return array|false False if it isn't a proxy, otherwise ['proxy' => checks, 'servers' => [id => ['name', 'type', 'proxyName', 'checks']],
     *                     'remote' => [id => ['proxyName', 'address', 'reached' (whether this PC could connect to it, null if the address couldn't be read)]]].
     *                     Each check is ['ok' => bool, 'level' => "error", "warning" or "info", 'text' => ..., 'fix' => fix name or null].
     */
    public static function proxyChecks(string $proxyId, array $startSettings=[], array $remote=[], array $serverIps=[]):array|false{
        if(!self::validateId($proxyId, false) || !self::isProxy($proxyId)){
            return false;
        }
        $check = fn(bool $ok, string $level, string $text, ?string $fix=null) => ['ok' => $ok, 'level' => $level, 'text' => $text, 'fix' => $ok ? null : $fix];

        $routes = self::proxyRoutes($proxyId, $remote);
        if($routes === false){
            return ['proxy' => [$check(false, "error", "velocity.toml couldn't be read, start the proxy once to make it")], 'servers' => [], 'remote' => []];
        }
        $config = toml::parseFile(self::proxyFile($proxyId, "velocity.toml"));
        $secret = self::proxySecret($proxyId);
        $proxyPort = self::serverPort($proxyId);

        $proxyChecks = [
            $check(($config['player-info-forwarding-mode'] ?? "") === "modern", "error", "Player info forwarding is modern, which tells servers who each player is securely", "proxyForwardingMode"),
            $check($secret !== null, "error", "The proxy has a forwarding secret", "proxySecret"),
            $check(($config['online-mode'] ?? false) === true, "warning", "The proxy checks players' accounts (online-mode), as the servers behind it don't", "proxyOnlineMode"),
        ];

        // A route where every server has a whitelist turns away players who aren't on any of them, rather than sending them somewhere open.
        $whitelisted = function(string $name) use ($routes, $remote):bool{
            $serverId = $routes['serverIds'][$name] ?? null;
            if($serverId === null){
                return false;
            }
            if(isset($remote[$serverId]) && !self::validateId((string) $serverId, false)){
                return ($remote[$serverId]['whitelist'] ?? false) === true;
            }
            $whitelist = self::whitelistInfo((string) $serverId);
            return is_array($whitelist) && $whitelist['enabled'] === true;
        };
        $lists = [];
        foreach($routes['routes'] as $route){
            $lists[$route['hostname']] = $route['servers'];
        }
        if($routes['try'] !== []){
            $lists["The default servers"] = $routes['try'];
        }
        foreach($lists as $what => $list){
            if($list !== [] && count(array_filter($list, $whitelisted)) === count($list)){
                $proxyChecks[] = $check(false, "info", $what . ": every server in the list has its whitelist on, so players who aren't on any of them are turned away. To send them somewhere else, add a server without a whitelist to the end of the list");
            }
        }

        // Every server a route or the default uses, plus mcservers servers the proxy knows about.
        $ids = [];
        foreach($routes['serverIds'] as $name => $id){
            if($id !== null){
                $ids[$id] = $name;
            }
        }

        $servers = [];
        $remoteServers = [];
        foreach($ids as $id => $name){
            $id = (string) $id;
            $address = (string) $routes['servers'][$name];
            if(!self::validateId($id, false)){
                $reached = null;
                if(preg_match('/^\[?([^\[\]]+)\]?:(\d+)$/', $address, $m) === 1){
                    $reached = network::ping($m[1], (int) $m[2], 0.5);
                }
                $remoteServers[$id] = ['proxyName' => $name, 'address' => $address, 'reached' => $reached];
                continue;
            }
            $result = self::proxyServerChecks($id, [
                'secret' => $secret,
                'address' => $address,
                'expectedAddress' => "127.0.0.1:" . self::serverPort($id),
                'proxyPort' => $proxyPort,
                'serverIp' => array_key_exists($id, $serverIps) ? $serverIps[$id] : "127.0.0.1",
                'startSettings' => $startSettings[$id] ?? null
            ]);
            if(is_array($result)){
                $servers[$id] = $result + ['proxyName' => $name];
            }
        }

        return ['proxy' => $proxyChecks, 'servers' => $servers, 'remote' => $remoteServers];
    }
    /**
     * Checks a server behind a proxy, on the PC the server is on, which needn't be the proxy's.
     *
     * @param string $id The server's id.
     * @param array $context What it is checked against:
     * - secret: the proxy's forwarding secret, null if it hasn't got one.
     * - address: the address the proxy has for it in velocity.toml.
     * - expectedAddress: the address it should have, such as "127.0.0.1:21044", or "192.168.1.20:21044" for a proxy on another PC. Null to not check it.
     * - proxyPort: the proxy's port if the proxy is on this PC (it can't share it), null if it isn't.
     * - serverIp: the server-ip it should have, see setProxyRoutes(). Null for either "127.0.0.1" or "", when that isn't known.
     * - startSettings: proxyRelevantSettings() from when it started, if it is running.
     * @return array|false ['name', 'type', 'checks'], false if it can't be read.
     */
    public static function proxyServerChecks(string $id, array $context):array|false{
        $info = self::serverInfo($id);
        if(!is_array($info)){
            return false;
        }
        $check = fn(bool $ok, string $level, string $text, ?string $fix=null) => ['ok' => $ok, 'level' => $level, 'text' => $text, 'fix' => $ok ? null : $fix];
        $secret = is_string($context['secret'] ?? null) && $context['secret'] !== "" ? $context['secret'] : null;
        $type = (string) ($info['version']['type'] ?? "unknown");
        $mcVersion = (string) ($info['version']['version'] ?? "");
        $dir = self::serverDir($id);
        $checks = [];

        $port = self::serverPort($id);
        $address = (string) ($context['address'] ?? "");
        $expected = $context['expectedAddress'] ?? ("127.0.0.1:" . $port);
        if(is_string($expected)){
            if(str_starts_with($expected, "127.0.0.1:")){
                $checks[] = $check($address === $expected || $address === "localhost:" . $port, "error", "The proxy has the right port for it (" . $port . ")", "proxyAddresses");
            }
            else{
                $checks[] = $check($address === $expected, "error", "The proxy has the right address for it (" . $expected . ")", "proxyAddresses");
            }
        }
        if(is_int($context['proxyPort'] ?? null)){
            $checks[] = $check($port !== $context['proxyPort'], "error", "It doesn't use the same port as the proxy");
        }

        if(($info['spec']['hasPropertiesFile'] ?? false) === true){
            $properties = self::parseServerPropertiesFile($id);
            if(!is_array($properties)){
                $checks[] = $check(false, "warning", "server.properties couldn't be read, start the server once to make it");
            }
            else{
                $checks[] = $check(($properties['online-mode'] ?? "") === "false", "error", "online-mode is off, the proxy checks players' accounts instead", "onlineMode");
                $serverIp = (string) ($properties['server-ip'] ?? "");
                $wanted = array_key_exists('serverIp', $context) ? $context['serverIp'] : "127.0.0.1";
                if($wanted === "127.0.0.1"){
                    $checks[] = $check($serverIp === "127.0.0.1", "warning", "Players can only join through the proxy (server-ip=127.0.0.1)", "serverIp");
                }
                elseif($wanted === ""){
                    // A proxy on another PC can't reach a server that only listens on 127.0.0.1.
                    $checks[] = $check(!in_array($serverIp, ["127.0.0.1", "localhost", "::1"], true), "error", "The proxy's PC can reach it over the network (server-ip " . ($serverIp === "" ? "is blank" : "is " . $serverIp) . "), players who connect to it directly are turned away as they don't have the forwarding secret", "serverIp");
                }
                else{
                    $checks[] = $check(in_array($serverIp, ["127.0.0.1", ""], true), "warning", "server-ip is 127.0.0.1, or blank for a proxy on another PC", "serverIp");
                }
            }
        }

        if($type === "vanilla"){
            $checks[] = $check(false, "error", "Vanilla servers can't be told who players are by the proxy, so everyone would join with an offline account. Use Paper, Purpur, NeoForge or Forge instead");
        }
        elseif($type === "forge" || $type === "neoforge"){
            if($type === "forge" && version_compare($mcVersion, "1.13", "<")){
                $checks[] = $check(false, "error", "Forge for Minecraft before 1.13 can't use modern forwarding");
            }
            else{
                $pcf = is_string($dir) ? (glob(self::joinPath($dir, "mods", "*")) ?: []) : [];
                $hasPcf = (bool) array_filter($pcf, fn($f) => preg_match('/proxy[-_ ]?compatible[-_ ]?forge/i', basename($f)) === 1 && str_ends_with(strtolower($f), ".jar"));
                $checks[] = $check($hasPcf, "error", "Proxy Compatible Forge is installed, which lets " . ($type === "neoforge" ? "NeoForge" : "Forge") . " accept players from Velocity", "installPcf");

                $pcfConfig = is_string($dir) ? self::joinPath($dir, "config", "proxy-compatible-forge.toml") : "";
                $pcf = is_file($pcfConfig) ? toml::parseFile($pcfConfig) : null;
                $pcfOk = is_array($pcf) && ($pcf['forwarding']['enabled'] ?? false) === true && strtoupper((string) ($pcf['forwarding']['mode'] ?? "")) === "MODERN";
                $checks[] = $check($pcfOk, "error", "Proxy Compatible Forge is set to modern forwarding", "pcfConfig");
                $checks[] = $check($secret !== null && is_array($pcf) && (string) ($pcf['forwarding']['secret'] ?? "") === $secret, "error", "Proxy Compatible Forge has the proxy's forwarding secret", "pcfConfig");
            }
        }
        elseif($type === "paper" || $type === "purpur"){
            $paperFile = is_string($dir) ? self::joinPath($dir, "config", "paper-global.yml") : "";
            $paper = is_file($paperFile) ? yaml::parseFile($paperFile) : null;
            if(!is_array($paper)){
                $checks[] = $check(false, "warning", "config/paper-global.yml couldn't be read, start the server once to make it");
            }
            else{
                $velocity = $paper['proxies']['velocity'] ?? [];
                $checks[] = $check(($velocity['enabled'] ?? false) === true && ($velocity['online-mode'] ?? false) === true, "error", "Velocity support is on in paper-global.yml", "paperVelocity");
                $checks[] = $check($secret !== null && (string) ($velocity['secret'] ?? "") === $secret, "error", "paper-global.yml has the proxy's forwarding secret", "paperVelocity");
            }
            // With BungeeCord forwarding on, Paper expects BungeeCord's data rather than Velocity's and turns players away
            // ("If you wish to use IP forwarding, please enable it in your BungeeCord config as well!").
            // Paper 26.x and newer don't have a spigot.yml, so there is only something to check on older servers.
            $spigotFile = is_string($dir) ? self::joinPath($dir, "spigot.yml") : "";
            $spigot = is_file($spigotFile) ? yaml::parseFile($spigotFile) : null;
            if(is_file($spigotFile) && !is_array($spigot)){
                $checks[] = $check(false, "warning", "spigot.yml couldn't be read");
            }
            elseif(is_array($spigot)){
                $checks[] = $check(($spigot['settings']['bungeecord'] ?? false) !== true, "error", "BungeeCord forwarding is off in spigot.yml, as Velocity's is used instead", "spigotBungeecord");
            }
        }
        else{
            $checks[] = $check(false, "warning", "mcservers can't check " . $type . " servers, make sure it can accept Velocity's modern forwarding");
        }

        // Settings changed since a running server started, so it needs a restart to use them.
        if(is_array($context['startSettings'] ?? null)){
            $changed = self::proxyRelevantSettings($id) != $context['startSettings'];
            $checks[] = $check(!$changed, "warning", $changed ? "Its settings changed since it started, restart it to use them" : "It's running with its current settings", "restart");
        }

        return ['name' => (string) ($info['name'] ?? $id), 'type' => $type, 'checks' => $checks];
    }
    /**
     * The settings that matter for running behind a proxy, to tell whether they changed since a server started.
     */
    private static function proxyRelevantSettings(string $id):array{
        $settings = [];
        $properties = self::parseServerPropertiesFile($id);
        if(is_array($properties)){
            foreach(['online-mode', 'server-ip', 'server-port'] as $key){
                $settings['properties'][$key] = (string) ($properties[$key] ?? "");
            }
        }
        $dir = self::serverDir($id);
        if(is_string($dir)){
            $pcfFile = self::joinPath($dir, "config", "proxy-compatible-forge.toml");
            $pcf = is_file($pcfFile) ? toml::parseFile($pcfFile) : null;
            if(is_array($pcf)){
                $settings['pcf'] = [$pcf['forwarding']['enabled'] ?? null, $pcf['forwarding']['mode'] ?? null, $pcf['forwarding']['secret'] ?? null];
            }
            $paperFile = self::joinPath($dir, "config", "paper-global.yml");
            $paper = is_file($paperFile) ? yaml::parseFile($paperFile) : null;
            if(is_array($paper)){
                $settings['paper'] = $paper['proxies']['velocity'] ?? null;
            }
            $spigotFile = self::joinPath($dir, "spigot.yml");
            $spigot = is_file($spigotFile) ? yaml::parseFile($spigotFile) : null;
            if(is_array($spigot)){
                $settings['bungeecord'] = $spigot['settings']['bungeecord'] ?? null;
            }
            $mods = array_map('basename', glob(self::joinPath($dir, "mods", "*.jar")) ?: []);
            sort($mods);
            $settings['mods'] = $mods;
        }
        return $settings;
    }
    /**
     * Fixes something proxyChecks() found.
     *
     * @param string $proxyId The proxy's server id.
     * @param string $fix The check's fix name.
     * @param string|null $serverId The server behind the proxy it is for, null for the proxy's own. A server on another PC is fixed there by the main PC with proxyServerFix().
     * @param array $remote Servers on other PCs, see setProxyRoutes().
     * @param array $serverIps The server-ip each server on this PC should have, see setProxyRoutes().
     * @return array ['success' => bool, 'error' => string, 'restart' => the id of the server that needs restarting for it, or null].
     */
    public static function proxyFix(string $proxyId, string $fix, ?string $serverId=null, array $remote=[], array $serverIps=[]):array{
        $fail = fn(string $error) => ['success' => false, 'error' => $error, 'restart' => null];
        $done = fn(?string $restart) => ['success' => true, 'error' => "", 'restart' => $restart];

        $routes = self::proxyRoutes($proxyId, $remote);
        if($routes === false){
            return $fail("velocity.toml couldn't be read, start the proxy once to make it");
        }
        if($serverId !== null && !in_array($serverId, $routes['serverIds'], true)){
            return $fail("Server " . $serverId . " isn't behind this proxy");
        }
        $velocityFile = self::proxyFile($proxyId, "velocity.toml");

        switch($fix){
            case "proxyForwardingMode":
            case "proxyOnlineMode":
                $setting = $fix === "proxyForwardingMode" ? 'player-info-forwarding-mode = "modern"' : 'online-mode = true';
                $key = $fix === "proxyForwardingMode" ? "player-info-forwarding-mode" : "online-mode";
                $text = (string) @file_get_contents($velocityFile);
                $new = preg_replace('/^' . preg_quote($key, '/') . '\s*=.*$/m', $setting, $text, 1, $count);
                if(!$count){
                    $new = preg_replace('/^(\s*\[)/m', $setting . "\n$1", $text, 1);
                }
                if(!is_string($new) || !is_array(toml::parse($new)) || !self::writeFileSafely($velocityFile, $new)){
                    return $fail("Failed to change velocity.toml");
                }
                return $done($proxyId);

            case "proxySecret":
                $config = toml::parseFile($velocityFile);
                $secretFile = is_string($config['forwarding-secret-file'] ?? null) && $config['forwarding-secret-file'] !== "" ? $config['forwarding-secret-file'] : "forwarding.secret";
                if(str_contains($secretFile, "..") || self::proxySecret($proxyId) !== null){
                    return $fail("The proxy already has a forwarding secret");
                }
                if(!self::writeFileSafely(self::proxyFile($proxyId, $secretFile), self::randomStuff(24))){
                    return $fail("Failed to save the forwarding secret");
                }
                return $done($proxyId);

            case "proxyAddresses":
                // Saving the routes again writes each server's current port.
                $ref = fn(string $name) => $routes['serverIds'][$name] ?? $name;
                $current = [];
                foreach($routes['routes'] as $route){
                    $current[] = ['hostname' => $route['hostname'], 'servers' => array_map($ref, $route['servers'])];
                }
                // Only the addresses change, servers keep their server-ip unless the main PC says what it should be.
                $keepServerIps = array_fill_keys(array_map('strval', array_filter($routes['serverIds'])), null);
                $result = self::setProxyRoutes($proxyId, $current, array_map($ref, $routes['try']), array_keys($routes['servers']), $remote, array_replace($keepServerIps, $serverIps));
                return $result['success'] ? $done(null) : $fail($result['error']);
        }

        if($serverId === null){
            return $fail("Unknown fix " . $fix);
        }
        if(!self::validateId($serverId, false)){
            return $fail("Server " . $serverId . " is on another PC, so it is fixed there");
        }
        return self::proxyServerFix($serverId, $fix, self::proxySecret($proxyId), array_key_exists($serverId, $serverIps) && is_string($serverIps[$serverId]) ? $serverIps[$serverId] : "127.0.0.1");
    }
    /**
     * Fixes something proxyServerChecks() found on a server behind a proxy, on the PC the server is on.
     *
     * @param string $serverId The server.
     * @param string $fix The check's fix name.
     * @param string|null $secret The proxy's forwarding secret.
     * @param string $serverIp The server-ip it should have, see setProxyRoutes().
     * @return array ['success' => bool, 'error' => string, 'restart' => the id of the server that needs restarting for it, or null].
     */
    public static function proxyServerFix(string $serverId, string $fix, ?string $secret, string $serverIp="127.0.0.1"):array{
        $fail = fn(string $error) => ['success' => false, 'error' => $error, 'restart' => null];
        $done = fn(?string $restart) => ['success' => true, 'error' => "", 'restart' => $restart];
        $secret = is_string($secret) && $secret !== "" ? $secret : null;

        $dir = self::serverDir($serverId);
        $info = self::serverInfo($serverId);
        if(!is_string($dir) || !is_array($info)){
            return $fail("Server " . $serverId . " couldn't be read");
        }

        switch($fix){
            case "onlineMode":
            case "serverIp":
                $edit = $fix === "onlineMode" ? ['online-mode' => 'false'] : ['server-ip' => $serverIp];
                return self::editServerPropertiesFile($serverId, $edit) ? $done($serverId) : $fail("Failed to change server.properties");

            case "installPcf":
                $loader = $info['version']['type'] === "neoforge" ? "neoforge" : "forge";
                $versions = modrinth_api::listProjectVersions("proxy-compatible-forge", (string) $info['version']['version'], $loader);
                if(!is_array($versions) || $versions === []){
                    return $fail("No version of Proxy Compatible Forge was found on Modrinth for " . ucfirst($loader) . " " . $info['version']['version']);
                }
                $releases = array_values(array_filter($versions, fn($v) => ($v['version_type'] ?? "") === "release"));
                $version = $releases[0] ?? $versions[0];
                $result = self::addModrinthContentToServer($serverId, "proxy-compatible-forge", (string) $version['id'], "mod");
                if(!str_starts_with($result, "Success")){
                    return $fail("Installing Proxy Compatible Forge failed: " . trim($result));
                }
                // Its settings are written now, so it has the secret from its first start.
                $config = self::writePcfConfig($secret, $dir);
                return $config === "" ? $done($serverId) : $fail("Proxy Compatible Forge was installed, but " . $config);

            case "pcfConfig":
                $config = self::writePcfConfig($secret, $dir);
                return $config === "" ? $done($serverId) : $fail($config);

            case "paperVelocity":
                if($secret === null){
                    return $fail("The proxy has no forwarding secret yet, fix that first");
                }
                $paperFile = self::joinPath($dir, "config", "paper-global.yml");
                $paper = yaml::parseFile($paperFile);
                if(!is_array($paper)){
                    return $fail("config/paper-global.yml couldn't be read, start the server once to make it");
                }
                $paper['proxies']['velocity']['enabled'] = true;
                $paper['proxies']['velocity']['online-mode'] = true;
                $paper['proxies']['velocity']['secret'] = $secret;
                $yaml = yaml::dump($paper);
                if(!is_string($yaml) || !self::writeFileSafely($paperFile, $yaml)){
                    return $fail("Failed to save paper-global.yml");
                }
                return $done($serverId);

            case "spigotBungeecord":
                $spigotFile = self::joinPath($dir, "spigot.yml");
                $text = @file_get_contents($spigotFile);
                if(!is_string($text) || !is_array(yaml::parse($text))){
                    return $fail("spigot.yml couldn't be read, start the server once to make it");
                }
                // Only the bungeecord line under settings is changed, so spigot.yml keeps its comments.
                $newText = preg_replace('/^(settings:\s*(?:\r?\n(?:[ \t]+[^\r\n]*|[ \t]*#[^\r\n]*|[ \t]*))*?\r?\n[ \t]+bungeecord:[ \t]*)true\b/m', '${1}false', $text, 1, $count);
                if(!is_string($newText) || $count !== 1){
                    $spigot = yaml::parse($text);
                    $spigot['settings']['bungeecord'] = false;
                    $newText = yaml::dump($spigot);
                }
                $check = is_string($newText) ? yaml::parse($newText) : null;
                if(!is_array($check) || ($check['settings']['bungeecord'] ?? null) !== false || !self::writeFileSafely($spigotFile, $newText)){
                    return $fail("Failed to save spigot.yml");
                }
                return $done($serverId);

            case "restart":
                return $done($serverId);
        }

        return $fail("Unknown fix " . $fix);
    }
    /**
     * Sets Proxy Compatible Forge to modern forwarding with the proxy's secret, keeping its other settings.
     *
     * @return string "" on success, otherwise what went wrong.
     */
    private static function writePcfConfig(?string $secret, string $serverDir):string{
        if($secret === null){
            return "the proxy has no forwarding secret yet, fix that first";
        }
        $file = self::joinPath($serverDir, "config", "proxy-compatible-forge.toml");
        $values = ['enabled' => 'true', 'mode' => '"MODERN"', 'secret' => self::tomlString($secret)];

        $text = is_file($file) ? (string) @file_get_contents($file) : "";
        if(!str_contains($text, "[forwarding]")){
            // Proxy Compatible Forge adds the rest of its settings when the server starts.
            $text = "#Config version, DO NOT CHANGE THIS\nversion = 2.0\n\n[forwarding]\n";
        }
        $lines = preg_split('/\r?\n/', $text);
        $inForwarding = false;
        $set = [];
        $insertAt = null;
        foreach($lines as $i => $line){
            $trimmed = trim($line);
            if(preg_match('/^\[[^\]]+\]$/', $trimmed) === 1){
                if($inForwarding && $insertAt === null){
                    $insertAt = $i;
                }
                $inForwarding = $trimmed === "[forwarding]";
                continue;
            }
            if($inForwarding && preg_match('/^(\s*)(enabled|mode|secret)\s*=/', $line, $m) === 1){
                $lines[$i] = $m[1] . $m[2] . " = " . $values[$m[2]];
                $set[$m[2]] = true;
            }
        }
        $missing = [];
        foreach($values as $key => $value){
            if(!isset($set[$key])){
                $missing[] = "\t" . $key . " = " . $value;
            }
        }
        if($missing !== []){
            if($insertAt === null){
                // [forwarding] is the last section.
                while($lines !== [] && trim(end($lines)) === ""){
                    array_pop($lines);
                }
                $lines = array_merge($lines, $missing, [""]);
            }
            else{
                array_splice($lines, $insertAt, 0, $missing);
            }
        }

        $new = implode(str_contains($text, "\r\n") ? "\r\n" : "\n", $lines);
        if(!is_array(toml::parse($new))){
            return "the new proxy-compatible-forge.toml couldn't be read back, it wasn't changed";
        }
        if(!self::ensureDir(dirname($file)) || !self::writeFileSafely($file, $new)){
            return "proxy-compatible-forge.toml couldn't be saved";
        }
        return "";
    }

    //Backups
    /**
     * The automatic backup settings a server gets when its mcserversInfo.json doesn't say otherwise.
     * - enabled: whether the server is backed up automatically.
     * - time: the time of day, 24 hour "HH:MM" in this computer's time zone.
     * - days: the days of the week it is backed up on, "mon" to "sun".
     * - keep: how many automatic backups to keep: the newest of each of the last daily days, then the newest of each of the weekly
     *   weeks (Monday to Sunday) before those, then of the monthly months before those, see autoBackupsToKeep(). Backups made by hand are never deleted.
     * - maxSizeGB: the most space the server's automatic backups may use together, the oldest are deleted to stay under it, 0 for no limit.
     * - skipIfUnused: don't back up a server that hasn't been started since its last backup.
     * - warnPlayersMinutes: how long players are warned before a running server is stopped for the backup.
     *
     * @return array The default settings.
     */
    public static function autoBackupDefaults():array{
        return [
            "enabled" => true,
            "time" => "04:00",
            "days" => self::BACKUP_DAYS,
            "keep" => [
                "daily" => 3,
                "weekly" => 1,
                "monthly" => 0
            ],
            "maxSizeGB" => 0,
            "skipIfUnused" => true,
            "warnPlayersMinutes" => 5,
            "onlineOnly" => false,           // In a OneDrive folder: make every backup but the newest online-only, see manager_onlineOnlyBackups()
            "onlineOnlyAfterHours" => 12     // once it is this old, giving OneDrive time to upload it
        ];
    }
    /**
     * A server's automatic backup settings, with defaults for anything it doesn't set.
     */
    private static function autoBackupSettings(array $serverInfo):array{
        $settings = self::autoBackupDefaults();
        if(isset($serverInfo['autoBackup']) && is_array($serverInfo['autoBackup'])){
            $settings = array_replace_recursive($settings, $serverInfo['autoBackup']);
            // A list replaces the default list rather than being merged into it item by item.
            if(is_array($serverInfo['autoBackup']['days'] ?? null)){
                $settings['days'] = $serverInfo['autoBackup']['days'];
            }
        }
        $settings['days'] = array_values(array_intersect(self::BACKUP_DAYS, array_map(fn($day) => strtolower((string) $day), (array) $settings['days'])));
        return $settings;
    }
    /**
     * A backup name made from the time, e.g. auto-2026-12-11_04-00-00.
     */
    private static function backupName(string $kind):string{
        return $kind . "-" . date("Y-m-d_H-i-s");
    }
    private static function validBackupName(string $name):bool{
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,99}$/', $name) === 1;
    }
    /**
     * When an automatic backup was made, from its name, or null if the name isn't one.
     */
    private static function autoBackupTime(string $name):?int{
        if(preg_match('/^auto-(\d{4})-(\d{2})-(\d{2})_(\d{2})-(\d{2})(?:-(\d{2}))?$/', $name, $m) !== 1){
            return null;
        }
        $time = mktime((int) $m[4], (int) $m[5], (int) ($m[6] ?? 0), (int) $m[2], (int) $m[3], (int) $m[1]);
        return $time === false ? null : $time;
    }
    /**
     * The most recent time a backup at a time of day, on the given days of the week, was due.
     * Null if the time isn't "HH:MM" or there are no days.
     */
    private static function lastAutoBackupSlot(string $timeOfDay, ?array $days=null, ?int $now=null):?int{
        return self::autoBackupSlot($timeOfDay, $days ?? self::BACKUP_DAYS, $now ?? time(), -1);
    }
    /**
     * The next time a backup at a time of day, on the given days of the week, is due. Null as for lastAutoBackupSlot().
     */
    private static function nextAutoBackupSlot(string $timeOfDay, ?array $days=null, ?int $now=null):?int{
        return self::autoBackupSlot($timeOfDay, $days ?? self::BACKUP_DAYS, $now ?? time(), 1);
    }
    private static function autoBackupSlot(string $timeOfDay, array $days, int $now, int $direction):?int{
        if(preg_match('/^(\d{1,2}):(\d{2})$/', trim($timeOfDay), $m) !== 1 || (int) $m[1] > 23 || (int) $m[2] > 59){
            return null;
        }
        for($offset = 0; $offset <= 7; $offset++){
            $day = (int) date("j", $now) + $offset * $direction;
            $slot = mktime((int) $m[1], (int) $m[2], 0, (int) date("n", $now), $day, (int) date("Y", $now));
            if($slot === false || ($direction < 0 ? $slot > $now : $slot <= $now)){
                continue;
            }
            if(in_array(strtolower(date("D", $slot)), $days, true)){
                return $slot;
            }
        }
        return null;
    }
    /**
     * Picks which automatic backups to keep: the newest backup of each of the last few days, then the newest of each of the
     * weeks before those, then of the months before those. Each only counts backups the one before didn't already keep,
     * so 3 daily and 1 weekly always keeps 4 backups, the weekly one being 3 to 9 days old. The newest is always kept.
     *
     * @param array $backups Backup name => unix time it was made.
     * @param array $keep How many to keep: ['daily' => 3, 'weekly' => 1, 'monthly' => 0].
     * @return array The names of the backups to keep.
     */
    public static function autoBackupsToKeep(array $backups, array $keep):array{
        arsort($backups);
        $kept = [];

        foreach([['daily', 'Y-m-d'], ['weekly', 'o-W'], ['monthly', 'Y-m']] as [$tier, $format]){
            $count = max(0, (int) ($keep[$tier] ?? 0));
            $added = 0;
            $lastPeriod = null;
            foreach($backups as $name => $time){
                if($added >= $count){
                    break;
                }
                // Only the newest backup of each day, week or month.
                $period = date($format, $time);
                if($period === $lastPeriod){
                    continue;
                }
                $lastPeriod = $period;

                if(!isset($kept[$name])){
                    $kept[$name] = true;
                    $added++;
                }
            }
        }

        if(!empty($backups)){
            $kept[array_key_first($backups)] = true;
        }

        return array_map('strval', array_keys($kept));
    }
    /**
     * Which automatic backups the keep and maxSizeGB settings keep.
     *
     * @param array $backups Backup name => unix time it was made.
     * @param array $sizes Backup name => size in bytes.
     * @return array The names of the backups to keep.
     */
    private static function autoBackupsKept(array $backups, array $sizes, array $settings):array{
        $keep = self::autoBackupsToKeep($backups, is_array($settings['keep'] ?? null) ? $settings['keep'] : []);

        // Over the size limit, the oldest kept backups go too, but never the newest.
        $limit = is_numeric($settings['maxSizeGB'] ?? null) ? (float) $settings['maxSizeGB'] * 1024 ** 3 : 0;
        if($limit > 0){
            usort($keep, fn($a, $b) => $backups[$a] <=> $backups[$b]);
            $total = array_sum(array_map(fn($name) => $sizes[$name], $keep));
            while($total > $limit && count($keep) > 1){
                $total -= $sizes[array_shift($keep)];
            }
        }
        return $keep;
    }
    /**
     * A server's backups, newest first.
     *
     * @return array|false A list of ['name', 'time' (unix time), 'size' (bytes), 'auto' (made automatically, so it can be deleted by the keep settings)], or false for an invalid id.
     */
    public static function listBackups(string $id):array|false{
        return self::validateId($id, false) ? self::listBackupFiles($id) : false;
    }
    /**
     * The backups in a server's backups folder on this PC, whichever PC the server is on, see listBackups().
     */
    private static function listBackupFiles(string $id):array|false{
        $backupsPath = self::settingPath("backupsPath");
        if(preg_match('/^\d{3}$/', $id) !== 1 || !is_string($backupsPath)){
            return false;
        }
        $list = [];
        foreach(self::backupArchives(self::joinPath($backupsPath, $id)) as $name => $file){
            $name = (string) $name;
            $autoTime = self::autoBackupTime($name);
            $list[] = ['name' => $name, 'time' => $autoTime ?? (int) @filemtime($file), 'size' => (int) @filesize($file), 'auto' => $autoTime !== null, 'type' => pathinfo($file, PATHINFO_EXTENSION)];
        }
        usort($list, fn($a, $b) => $b['time'] <=> $a['time']);
        return $list;
    }
    /**
     * The archive of a backup in a backups folder, whichever type it is (see BACKUP_TYPES), or null if there is none.
     */
    private static function backupArchive(string $folder, string $name):?string{
        if(!self::validBackupName($name)){
            return null;
        }
        foreach(self::BACKUP_TYPES as $type){
            $file = self::joinPath($folder, $name . "." . $type);
            if(is_file($file)){
                return $file;
            }
        }
        return null;
    }
    /**
     * The backup archives in a folder of every type, optionally only names starting with something (such as "auto-").
     *
     * @return array Backup name => archive path.
     */
    private static function backupArchives(string $folder, string $prefix=""):array{
        $found = [];
        foreach(self::BACKUP_TYPES as $type){
            foreach(glob(self::joinPath($folder, $prefix . "*." . $type)) ?: [] as $file){
                $name = basename($file, "." . $type);
                // A name made both ways keeps the first type (7z).
                if(!isset($found[$name])){
                    $found[$name] = $file;
                }
            }
        }
        return $found;
    }
    /**
     * The type new backups are made as: the backupFormat setting, "7z" unless it is "rar" and RAR can create archives on this PC.
     */
    private static function backupFormat():string{
        if(settings::read("backupFormat") === "rar"){
            if(class_exists('e_rar') && (!method_exists('e_rar', 'canCreate') || e_rar::canCreate())){
                return "rar";
            }
            mklog(2, "The backupFormat setting is rar, but RAR can't create archives on this PC, making a 7z backup");
        }
        return "7z";
    }
    /**
     * The command that extracts a backup archive of either type into a folder (which needs to exist), or why there isn't one.
     * 7z backups need 7zip, rar ones need RAR, an unrar or 7zip with RAR support.
     */
    private static function backupExtractCommand(string $archive, string $destDir):string|array{
        if(str_ends_with(strtolower($archive), ".rar")){
            $command = class_exists('e_rar') && method_exists('e_rar', 'extractCmd') ? e_rar::extractCmd($archive, $destDir) : null;
            if($command === null && class_exists('e_7zip') && e_7zip::supportsRar()){
                $command = e_7zip::extractCmd($archive, $destDir);
            }
            return $command ?? ['error' => "This is an older RAR backup, and nothing on this PC can open .rar files: install RAR, or unrar (the e_rar package can)"];
        }
        $command = class_exists('e_7zip') ? e_7zip::extractCmd($archive, $destDir) : null;
        return $command ?? ['error' => "7zip isn't installed on this PC, it is needed to extract the backup"];
    }
    /**
     * A server's backups folder as a full path, as the backups path can be relative to PHP-CLI's folder.
     */
    private static function backupsFolder(string $id):?string{
        $backupsPath = self::settingPath("backupsPath");
        if(!is_string($backupsPath) || preg_match('/^\d{3}$/', $id) !== 1){
            return null;
        }
        // realpath() goes to the folder's drive or share, so it is only asked again every BACKUP_STATE_RECHECK seconds.
        $cached = self::$backupsRootCache;
        if(is_array($cached) && $cached['setting'] === $backupsPath && time() - $cached['checked'] < self::BACKUP_STATE_RECHECK){
            return self::joinPath($cached['path'], $id);
        }
        $full = realpath($backupsPath);
        if(is_string($full)){
            self::$backupsRootCache = ['setting' => $backupsPath, 'path' => $full, 'checked' => time()];
        }
        return self::joinPath(is_string($full) ? $full : $backupsPath, $id);
    }
    /**
     * The OneDrive folder a path is in, or null if it isn't in one (or this isn't Windows). OneDrive's folders are the ones in the
     * OneDrive, OneDriveConsumer and OneDriveCommercial environment variables, or folders named OneDrive or "OneDrive - [organisation]".
     */
    public static function oneDriveFolder(string $path):?string{
        if(PHP_OS_FAMILY !== "Windows" || $path === "" || str_starts_with(str_replace("/", "\\", $path), "\\\\")){
            return null; // A network share is OneDrive's on the PC it is on, which does the OneDrive things, see managedOneDriveFolder()
        }
        $normal = fn(string $p) => rtrim(strtolower(str_replace("/", "\\", $p)), "\\");
        $path = $normal($path);
        foreach(["OneDrive", "OneDriveConsumer", "OneDriveCommercial"] as $variable){
            $folder = getenv($variable);
            if(is_string($folder) && $folder !== "" && ($path === $normal($folder) || str_starts_with($path, $normal($folder) . "\\"))){
                return $folder;
            }
        }
        $parts = explode("\\", $path);
        foreach($parts as $i => $part){
            if($i > 0 && ($part === "onedrive" || str_starts_with($part, "onedrive - "))){
                return implode("\\", array_slice(explode("\\", str_replace("/", "\\", rtrim($path, "\\"))), 0, $i + 1));
            }
        }
        return null;
    }
    private const BACKUPS_MARKER = "mcservers-backups.json";
    /**
     * The marker in the backups folder: ['id' => the folder's random id, 'oneDriveBy' => the PC (communicator name) that does its OneDrive things, or null].
     * PCs sharing a backups folder (a network share) see the same id. The main PC, with the OneDrive folder, puts its name in it, so the PCs
     * reaching it over the network leave OneDrive to it, see managedOneDriveFolder(). Made when it is missing.
     */
    private static function backupsMarker():?array{
        $backupsPath = self::settingPath("backupsPath");
        if(!is_string($backupsPath) || !self::ensureDir($backupsPath)){
            return null;
        }
        $file = self::joinPath($backupsPath, self::BACKUPS_MARKER);
        $marker = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
        if(!is_array($marker) || !is_string($marker['id'] ?? null)){
            $marker = ['id' => bin2hex(random_bytes(8)), 'oneDriveBy' => null];
            if(!self::writeFileSafely($file, (string) json_encode($marker, JSON_PRETTY_PRINT))){
                return null;
            }
        }
        return $marker;
    }
    /**
     * The OneDrive folder this PC's backups folder is in, when this PC does its OneDrive things, otherwise null: when it isn't in OneDrive here
     * (a network share isn't), or another PC said it does them for this folder. The main PC (the one with nodes) always does them for its own,
     * a node only when no other PC has said so. Saying so is done here, so it happens whenever this PC looks.
     */
    private static function managedOneDriveFolder():?string{
        $backupsPath = self::settingPath("backupsPath");
        $full = is_string($backupsPath) ? realpath($backupsPath) : false;
        $oneDrive = is_string($full) ? self::oneDriveFolder($full) : null;
        if($oneDrive === null){
            return null;
        }
        $marker = self::backupsMarker();
        if($marker === null){
            return $oneDrive;
        }
        $me = self::thisPcName();
        $by = is_string($marker['oneDriveBy'] ?? null) ? $marker['oneDriveBy'] : null;
        if($by !== $me && ($by === null || self::nodes() !== [])){
            $marker['oneDriveBy'] = $me;
            self::writeFileSafely(self::joinPath($full, self::BACKUPS_MARKER), (string) json_encode($marker, JSON_PRETTY_PRINT));
            $by = $me;
        }
        return $by === $me ? $oneDrive : null;
    }
    /**
     * For the main PC: what it needs from a node for its servers' backups in OneDrive, see manager_onlineOnlyBackups().
     *
     * @return array ['marker' => the node's backups folder id, or null, 'servers' => id => ['onlineOnly', 'onlineOnlyAfterHours', 'busy' (a backup or restore is going on)]].
     */
    public static function onlineOnlyInfo():array{
        $servers = [];
        foreach(self::allServers() ?: [] as $id){
            $info = self::serverInfo((string) $id);
            if(is_array($info)){
                $settings = self::autoBackupSettings($info);
                $servers[(string) $id] = ['onlineOnly' => $settings['onlineOnly'], 'onlineOnlyAfterHours' => $settings['onlineOnlyAfterHours'], 'busy' => isset(self::$backupJobs[(string) $id])];
            }
        }
        return ['marker' => self::backupsMarker()['id'] ?? null, 'servers' => $servers];
    }
    /**
     * Whether the main PC does the OneDrive things for a server's backups on another PC: when that PC's backups folder is this PC's, in OneDrive.
     */
    private static function mainDoesOneDriveFor(?string $marker):bool{
        return is_string($marker) && self::managedOneDriveFolder() !== null && $marker === (self::backupsMarker()['id'] ?? null);
    }
    /**
     * Where each of a server's backups is when its backups folder is in OneDrive: name => "local" (on this PC, OneDrive decides),
     * "online" (online-only, downloaded again when it is needed) or "pinned" (always kept on this PC). Empty when it isn't in OneDrive.
     * Read with one attrib command: U is unpinned (online-only), P is pinned, O is offline.
     */
    public static function backupStorage(string $id):array{
        $folder = self::backupsFolder($id);
        if($folder === null || !is_dir($folder) || self::managedOneDriveFolder() === null){
            return [];
        }
        $out = [];
        foreach(self::BACKUP_TYPES as $type){
            exec('attrib ' . cmd::arg(self::joinPath($folder, "*." . $type)) . ' 2>&1', $out);
        }
        $storage = [];
        foreach($out as $line){
            // The attributes come before the file's path, which starts with a drive or \\.
            $type = strtolower(pathinfo(rtrim($line), PATHINFO_EXTENSION));
            if(preg_match('/^(.*?)\s*((?:[A-Za-z]:\\\\|\\\\\\\\).*)$/', rtrim($line), $m) !== 1 || !in_array($type, self::BACKUP_TYPES, true)){
                continue;
            }
            $flags = strtoupper(str_replace(" ", "", $m[1]));
            if(preg_match('/^[ARSHOIXVPUBL]*$/', $flags) !== 1){
                continue; // Not a file's line, such as "Access denied - [file]"
            }
            $name = basename(str_replace("\\", "/", $m[2]), "." . $type);
            $storage[$name] = str_contains($flags, "P") ? "pinned" : (str_contains($flags, "U") || str_contains($flags, "O") ? "online" : "local");
        }
        return $storage;
    }
    /**
     * Makes a backup online-only ("online": OneDrive frees its space on this PC once it has uploaded it) or keeps it on this PC
     * ("local": downloaded if it is online-only, then always kept here). Its backups folder needs to be in OneDrive.
     *
     * @return array ['success' => bool, 'error' => string].
     */
    public static function setBackupStorage(string $id, string $name, string $where):array{
        $folder = self::backupsFolder($id);
        $file = $folder !== null ? (self::backupArchive($folder, $name) ?? "") : "";
        if($file === ""){
            return ['success' => false, 'error' => "There is no backup called " . $name . " of server " . $id . " on this PC"];
        }
        if(self::managedOneDriveFolder() === null){
            return ['success' => false, 'error' => "The backups folder (" . $folder . ") isn't in a OneDrive folder on " . self::thisPcName() . ", or another PC looks after it"];
        }
        if(!in_array($where, ["online", "local"], true)){
            return ['success' => false, 'error' => "It can be made online or local"];
        }
        $out = [];
        $code = null;
        exec('attrib ' . ($where === "online" ? "+U -P " : "-U +P ") . cmd::arg($file) . ' 2>&1', $out, $code);
        if($code !== 0){
            return ['success' => false, 'error' => "attrib failed: " . trim(implode(" ", $out))];
        }
        mklog(1, "Backup " . $name . " of server " . $id . ($where === "online" ? " made online-only" : " kept on this PC"));
        return ['success' => true, 'error' => ""];
    }
    /**
     * Deletes one of a server's backups on this PC, unless it is being restored.
     *
     * @return array ['success' => bool, 'error' => string].
     */
    public static function deleteBackup(string $id, string $name):array{
        $folder = self::backupsFolder($id);
        $file = $folder !== null ? (self::backupArchive($folder, $name) ?? "") : "";
        if($file === ""){
            return ['success' => false, 'error' => "There is no backup called " . $name . " of server " . $id . " on this PC"];
        }
        $job = self::$backupJobs[$id] ?? null;
        if(is_array($job) && ($job['kind'] ?? "") === "restore" && $job['name'] === $name){
            return ['success' => false, 'error' => "Backup " . $name . " is being restored"];
        }
        if(!@unlink($file)){
            return ['success' => false, 'error' => "Backup " . $name . " couldn't be deleted, is it open somewhere?"];
        }
        // Older versions saved the server's settings next to the backup too.
        @unlink(self::joinPath($folder, $name . ".json"));
        mklog(1, "Deleted backup " . $name . " of server " . $id);
        return ['success' => true, 'error' => ""];
    }
    /**
     * For servers with onlineOnly on (see autoBackupDefaults()) whose backups folder is in OneDrive: every backup but the newest is made
     * online-only once it is onlineOnlyAfterHours old, so there is always one on this PC and the rest are online. Pinned ones are left alone.
     */
    private static function manager_onlineOnlyBackups():void{
        if(self::managedOneDriveFolder() === null){
            return;
        }
        $servers = self::onlineOnlyInfo()['servers'];
        // The main PC also does it for the nodes' servers whose backups are in its OneDrive folder, which they reach over the network.
        foreach(self::nodes() as $nodeName => $node){
            $result = self::nodeForward((string) $nodeName, "onlineOnlyInfo", []);
            if($result['success'] && is_array($result['result']) && self::mainDoesOneDriveFor($result['result']['marker'] ?? null)){
                $servers += is_array($result['result']['servers'] ?? null) ? $result['result']['servers'] : [];
            }
        }
        foreach($servers as $id => $settings){
            $id = (string) $id;
            if(!$settings['onlineOnly'] || $settings['busy']){
                continue;
            }
            $storage = self::backupStorage($id);
            $backups = $storage === [] ? [] : (self::listBackupFiles($id) ?: []);
            $hours = (float) $settings['onlineOnlyAfterHours'];
            foreach(array_slice($backups, 1) as $backup){
                if(($storage[$backup['name']] ?? null) === "local" && time() - $backup['time'] >= $hours * 3600){
                    $result = self::setBackupStorage($id, $backup['name'], "online");
                    if(!$result['success']){
                        mklog(2, "Failed to make backup " . $backup['name'] . " of server " . $id . " online-only: " . $result['error']);
                    }
                }
            }
        }
    }
    /**
     * A server's automatic backup settings and backups, for showing them.
     *
     * @return array|false ['settings' (with defaults filled in), 'next' (unix time of the next automatic backup, or null when they are off), 'nextText' (it as text),
     *                     'timeZone' (this computer's, which backup times are in), 'backups' (listBackups() with 'date' as text, automatic ones with
     *                     'kept': false if the current settings delete it after the next automatic backup)], or false.
     */
    public static function backupOverview(string $id):array|false{
        $info = self::validateId($id, false) ? self::serverInfo($id) : false;
        $backups = is_array($info) ? self::listBackups($id) : false;
        if(!is_array($info) || !is_array($backups)){
            return false;
        }
        $settings = self::autoBackupSettings($info);

        $times = [];
        $sizes = [];
        foreach($backups as $backup){
            if($backup['auto']){
                $times[$backup['name']] = $backup['time'];
                $sizes[$backup['name']] = $backup['size'];
            }
        }
        $kept = self::autoBackupsKept($times, $sizes, $settings);
        foreach($backups as $i => $backup){
            if($backup['auto']){
                $backups[$i]['kept'] = in_array($backup['name'], $kept, true);
            }
            $backups[$i]['date'] = date("D j M Y, H:i", $backup['time']);
        }

        // Where each backup is, when the backups folder is in OneDrive.
        $storage = self::backupStorage($id);
        foreach($backups as $i => $backup){
            $backups[$i]['storage'] = $storage[$backup['name']] ?? null;
        }

        $next = $settings['enabled'] && $settings['days'] !== [] ? self::nextAutoBackupSlot((string) $settings['time'], $settings['days']) : null;
        return [
            'settings' => $settings,
            'next' => $next,
            'nextText' => $next === null ? null : date("D j M Y, H:i", $next),
            'timeZone' => date_default_timezone_get(),
            'backups' => $backups,
            'windows' => PHP_OS_FAMILY === "Windows",
            'backupsFolder' => self::backupsFolder($id),
            'oneDrive' => self::managedOneDriveFolder(),
            // Another PC that looks after the folder's OneDrive things, when it is shared, see managedOneDriveFolder().
            'oneDriveBy' => ($by = self::backupsMarker()['oneDriveBy'] ?? null) !== self::thisPcName() ? $by : null,
            'backupsMarker' => self::backupsMarker()['id'] ?? null
        ];
    }
    /**
     * Changes a server's automatic backup settings in its mcserversInfo.json, see autoBackupDefaults() for what they are.
     * Changing the time or days never starts a backup straight away: the first one is at the next new backup time.
     *
     * @param string $id The server's id.
     * @param array $changes The settings to change, any not given stay as they are.
     * @return array ['success' => bool, 'error' => string].
     */
    public static function setAutoBackupSettings(string $id, array $changes):array{
        $info = self::validateId($id, false) ? self::serverInfo($id) : false;
        if(!is_array($info)){
            return ['success' => false, 'error' => "Server " . $id . " doesn't exist"];
        }
        $old = self::autoBackupSettings($info);
        $new = $old;

        if(array_key_exists('enabled', $changes)){
            if(!is_bool($changes['enabled'])){
                return ['success' => false, 'error' => "enabled must be true or false"];
            }
            $new['enabled'] = $changes['enabled'];
        }
        if(array_key_exists('time', $changes)){
            if(!is_string($changes['time']) || self::lastAutoBackupSlot($changes['time']) === null){
                return ['success' => false, 'error' => "The time must be a 24 hour time like 04:00"];
            }
            [$hours, $minutes] = explode(":", trim($changes['time']));
            $new['time'] = str_pad($hours, 2, "0", STR_PAD_LEFT) . ":" . $minutes;
        }
        if(array_key_exists('days', $changes)){
            $days = is_array($changes['days']) ? array_map(fn($day) => strtolower((string) $day), $changes['days']) : null;
            if($days === null || array_diff($days, self::BACKUP_DAYS) !== [] || $days === []){
                return ['success' => false, 'error' => "Pick at least one day of the week (mon to sun)"];
            }
            $new['days'] = array_values(array_intersect(self::BACKUP_DAYS, $days));
        }
        if(array_key_exists('keep', $changes)){
            if(!is_array($changes['keep'])){
                return ['success' => false, 'error' => "keep must have daily, weekly and monthly"];
            }
            foreach(['daily', 'weekly', 'monthly'] as $tier){
                if(array_key_exists($tier, $changes['keep'])){
                    $count = $changes['keep'][$tier];
                    if(!is_int($count) || $count < 0 || $count > 1000){
                        return ['success' => false, 'error' => "The number of " . $tier . " backups to keep must be a whole number from 0 to 1000"];
                    }
                    $new['keep'][$tier] = $count;
                }
            }
            if($new['keep']['daily'] + $new['keep']['weekly'] + $new['keep']['monthly'] === 0){
                return ['success' => false, 'error' => "Keep at least one automatic backup (the newest is always kept anyway)"];
            }
        }
        if(array_key_exists('maxSizeGB', $changes)){
            if(!is_int($changes['maxSizeGB']) && !is_float($changes['maxSizeGB']) || $changes['maxSizeGB'] < 0){
                return ['success' => false, 'error' => "The size limit must be a number of GB, 0 for no limit"];
            }
            $new['maxSizeGB'] = $changes['maxSizeGB'] == (int) $changes['maxSizeGB'] ? (int) $changes['maxSizeGB'] : (float) $changes['maxSizeGB'];
        }
        if(array_key_exists('skipIfUnused', $changes)){
            if(!is_bool($changes['skipIfUnused'])){
                return ['success' => false, 'error' => "skipIfUnused must be true or false"];
            }
            $new['skipIfUnused'] = $changes['skipIfUnused'];
        }
        if(array_key_exists('onlineOnly', $changes)){
            if(!is_bool($changes['onlineOnly'])){
                return ['success' => false, 'error' => "onlineOnly must be true or false"];
            }
            $new['onlineOnly'] = $changes['onlineOnly'];
        }
        if(array_key_exists('onlineOnlyAfterHours', $changes)){
            $hours = $changes['onlineOnlyAfterHours'];
            if(!is_int($hours) && !is_float($hours) || $hours < 1 || $hours > 8760){
                return ['success' => false, 'error' => "The hours before a backup is made online-only must be from 1 to 8760"];
            }
            $new['onlineOnlyAfterHours'] = $hours == (int) $hours ? (int) $hours : (float) $hours;
        }
        if(array_key_exists('warnPlayersMinutes', $changes)){
            $minutes = $changes['warnPlayersMinutes'];
            if(!is_int($minutes) && !is_float($minutes) || $minutes < 0 || $minutes > 120){
                return ['success' => false, 'error' => "The warning must be from 0 to 120 minutes"];
            }
            $new['warnPlayersMinutes'] = $minutes == (int) $minutes ? (int) $minutes : (float) $minutes;
        }

        $info['autoBackup'] = $new;
        if(!self::setServerInfo($id, $info)){
            return ['success' => false, 'error' => "Failed to save mcserversInfo.json"];
        }

        // A new time that has already passed today would otherwise count as a missed backup and start one now.
        if($new['enabled'] && ($new['time'] !== $old['time'] || $new['days'] !== $old['days'] || !$old['enabled'])){
            $slot = self::lastAutoBackupSlot($new['time'], $new['days']);
            if($slot !== null){
                self::setAutoBackupState($id, "lastSlot", $slot);
            }
        }
        // An automatic backup that hasn't started yet is cancelled when automatic backups are turned off.
        $job = self::$backupJobs[$id] ?? null;
        if(($new['enabled'] ?? true) === false && is_array($job) && $job['auto'] && in_array($job['phase'], ["waiting", "queued"], true)){
            $bypass = self::$bypassCommunicatorRunRequrement;
            self::$bypassCommunicatorRunRequrement = true;
            try{
                self::manager_run($id, "cancelBackup");
            }
            finally{
                self::$bypassCommunicatorRunRequrement = $bypass;
            }
        }
        return ['success' => true, 'error' => ""];
    }
    /**
     * Deletes a server's automatic backups that its keep and maxSizeGB settings don't keep. Backups made by hand are never deleted.
     */
    private static function pruneAutoBackups(string $id, array $settings):void{
        $backupsPath = self::settingPath("backupsPath");
        if(!is_string($backupsPath)){
            return;
        }
        $dir = self::joinPath($backupsPath, $id);

        $backups = [];
        $sizes = [];
        $archives = self::backupArchives($dir, "auto-");
        foreach($archives as $name => $file){
            $name = (string) $name;
            $time = self::autoBackupTime($name);
            if($time !== null){
                $backups[$name] = $time;
                $sizes[$name] = (int) @filesize($file);
            }
        }

        $keep = self::autoBackupsKept($backups, $sizes, $settings);

        foreach(array_keys($backups) as $name){
            $name = (string) $name;
            if(in_array($name, $keep, true)){
                continue;
            }
            if(@unlink($archives[$name])){
                @unlink(self::joinPath($dir, $name) . ".json");
                mklog(1, "Deleted old automatic backup " . $name . " of server " . $id);
            }
            else{
                mklog(2, "Failed to delete old automatic backup " . $name . " of server " . $id);
            }
        }
    }
    /**
     * A server's backup state: the last time an automatic backup was due (lastSlot), whether it has been started since its last backup (usedSinceBackup)
     * and its newest backup's name (latest). It is in backupState.json in the server's backups folder, so PCs sharing a backups folder (such as a
     * network share) never write the same file, as a server is only on one PC. It moves with the server.
     * Older versions kept every server's in autoBackups.json and latestBackups.json, which is carried over the first time.
     */
    private static function serverBackupState(string $id):array{
        return self::loadBackupState($id, false) ?? [];
    }
    /**
     * Reads a server's backup state, with any values still waiting to be saved (see setAutoBackupState()).
     *
     * The automatic backup check asks every 30 seconds for every server. Even looking at a file's size and times opens it on Windows, and over
     * a network share that happens on the PC the share is on, in OneDrive. So unless $fresh, what was last read or written is used, and the file
     * is only looked at again every BACKUP_STATE_RECHECK seconds (for changes made by hand), and only read again if it changed. Decisions and
     * writes use $fresh, so they go by the file as it is.
     *
     * @return array|null The state, or null if it can't be told just now: the backups folder can't be reached, or the file can't be read or
     * isn't complete (being written, or held by OneDrive). Nothing is decided or written from a guess then, as a write would replace the
     * rest of the state (whether the server was used, its newest backup) with nothing.
     */
    private static function loadBackupState(string $id, bool $fresh):?array{
        $folder = self::backupsFolder($id);
        if($folder === null){
            return null;
        }
        $file = self::joinPath($folder, "backupState.json");
        $cached = self::$backupStateCache[$file] ?? null;
        $pending = self::$pendingBackupState[$id] ?? [];
        if(!$fresh && is_array($cached) && time() - $cached['checked'] < self::BACKUP_STATE_RECHECK){
            return array_replace($cached['state'], $pending);
        }
        // Not sure just now: a quick look carries on with what was known, a decision waits.
        $unsure = fn():?array => !$fresh && is_array($cached) ? array_replace($cached['state'], $pending) : null;

        clearstatcache(true, $file);
        $stamp = self::backupStateStamp($file);
        if($stamp !== null){
            if(is_array($cached) && $cached['stamp'] === $stamp){
                self::$backupStateCache[$file]['checked'] = time();
                return array_replace($cached['state'], $pending);
            }
            $contents = @file_get_contents($file);
            $state = is_string($contents) ? json_decode($contents, true) : null;
            if(!is_array($state)){
                $age = time() - (int) @filemtime($file);
                if(!is_string($contents) || $age < 300){
                    return $unsure();
                }
                // Readable but not JSON for 5 minutes, it was left damaged: started again rather than never saving anything.
                mklog(2, "Server " . $id . "'s backup state " . $file . " was damaged, it is started again");
                $state = [];
            }
            self::$backupStateCache[$file] = ['stamp' => $stamp, 'state' => $state, 'checked' => time()];
            return array_replace($state, $pending);
        }

        // No file: a server that hasn't been backed up yet, or the backups folder (such as a network share) can't be reached just now.
        if(!is_dir(dirname($folder))){
            return $unsure();
        }
        unset(self::$backupStateCache[$file]);
        $state = [];
        $old = json_decode((string) @file_get_contents(self::joinPath(dirname($folder), "autoBackups.json")), true);
        if(is_array($old[$id] ?? null)){
            $state = $old[$id];
        }
        $latest = json_decode((string) @file_get_contents(self::joinPath(dirname($folder), "latestBackups.json")), true);
        if(is_string($latest[$id] ?? null)){
            $state['latest'] = $latest[$id];
        }
        if($state !== [] && self::ensureDir($folder) && self::writeFileSafely($file, (string) json_encode($state, JSON_PRETTY_PRINT))){
            // Moved, so a later server with this id doesn't get this one's backup times if backupState.json is deleted.
            self::forgetLegacyBackupState($id, dirname($folder));
            clearstatcache(true, $file);
            $stamp = self::backupStateStamp($file);
            if($stamp !== null){
                self::$backupStateCache[$file] = ['stamp' => $stamp, 'state' => $state, 'checked' => time()];
            }
            return array_replace($state, $pending);
        }
        // No file yet (a server that hasn't been backed up): remembered too, so the old shared files aren't read every 30 seconds.
        if($state === []){
            self::$backupStateCache[$file] = ['stamp' => null, 'state' => [], 'checked' => time()];
        }
        return array_replace($state, $pending);
    }
    /**
     * Takes a server out of the backups folder's autoBackups.json and latestBackups.json of mcservers before 1.36.0, deleting them once empty.
     */
    private static function forgetLegacyBackupState(string $id, string $backupsRoot):void{
        foreach(["autoBackups.json", "latestBackups.json"] as $name){
            $path = self::joinPath($backupsRoot, $name);
            if(!is_file($path)){
                continue;
            }
            $old = json_decode((string) @file_get_contents($path), true);
            if(!is_array($old) || !array_key_exists($id, $old)){
                continue;
            }
            unset($old[$id]);
            if($old === []){
                @unlink($path);
            }
            elseif(!self::writeFileSafely($path, (string) json_encode($old, JSON_PRETTY_PRINT))){
                mklog(2, "Failed to take server " . $id . " out of " . $path);
            }
        }
    }
    /**
     * Saves one value of a server's backup state. The file is read again first and only this value changed in it. If it can't be read or
     * written just now (a network share that is away, OneDrive holding the file) the value waits and is saved by the automatic backup check
     * once it can be, and is used meanwhile.
     */
    private static function setAutoBackupState(string $id, string $key, mixed $value):void{
        self::$pendingBackupState[$id][$key] = $value;
        self::savePendingBackupState($id);
    }
    private static function savePendingBackupState(string $id):bool{
        if((self::$pendingBackupState[$id] ?? []) === []){
            unset(self::$pendingBackupState[$id]);
            return true;
        }
        $folder = self::backupsFolder($id);
        if($folder === null){
            unset(self::$pendingBackupState[$id]);
            return false;
        }
        $file = self::joinPath($folder, "backupState.json");

        $state = self::loadBackupState($id, true);
        if($state === null){
            if(!isset(self::$backupStateWaitWarned[$id])){
                self::$backupStateWaitWarned[$id] = true;
                mklog(2, "Couldn't read " . $file . " just now, the backup state of server " . $id . " is saved once it can be");
            }
            return false;
        }
        $onDisk = self::$backupStateCache[$file] ?? null;
        if(is_array($onDisk) && $onDisk['stamp'] !== null && $onDisk['state'] == $state){
            unset(self::$pendingBackupState[$id], self::$backupStateWaitWarned[$id]);
            return true;
        }

        self::$lastFileError = null;
        if(!self::ensureDir($folder) || !self::writeFileSafely($file, (string) json_encode($state, JSON_PRETTY_PRINT))){
            if(!isset(self::$backupStateWaitWarned[$id])){
                self::$backupStateWaitWarned[$id] = true;
                mklog(2, "Failed to save the backup state of server " . $id . ", it is tried again: " . (self::$lastFileError ?? "unknown error"));
            }
            unset(self::$backupStateCache[$file]);
            return false;
        }
        unset(self::$pendingBackupState[$id], self::$backupStateWaitWarned[$id]);
        clearstatcache(true, $file);
        $stamp = self::backupStateStamp($file);
        if($stamp !== null){
            self::$backupStateCache[$file] = ['stamp' => $stamp, 'state' => $state, 'checked' => time()];
        }
        else{
            unset(self::$backupStateCache[$file]);
        }
        return true;
    }
    /**
     * A file's size, times and inode (a file replaced by writeFileSafely() is a new one), read without opening it, or null if it isn't there.
     */
    private static function backupStateStamp(string $file):?string{
        $stat = @stat($file);
        return is_array($stat) && is_file($file) ? implode(":", [$stat['size'], $stat['mtime'], $stat['ctime'], $stat['ino']]) : null;
    }
    /**
     * Queues the automatic backups that are due. The first time a server is seen nothing is due, its first backup is at its next backup time.
     * A backup time missed while PHP-CLI wasn't running is caught up once.
     */
    private static function manager_scheduleAutoBackups():void{
        $servers = self::allServers();
        if(!is_array($servers)){
            return;
        }
        // Remembered backup states of servers no longer on this PC are forgotten, so one that comes back reads its file again.
        $here = array_flip(array_map("strval", $servers));
        foreach(array_keys(self::$backupStateCache) as $file){
            if(!isset($here[basename(dirname($file))])){
                unset(self::$backupStateCache[$file]);
            }
        }
        // Values that couldn't be saved before (the backups folder couldn't be reached), tried again.
        foreach(array_keys(self::$pendingBackupState) as $pendingId){
            if(!isset($here[(string) $pendingId])){
                unset(self::$pendingBackupState[$pendingId], self::$backupStateWaitWarned[$pendingId]);
                continue;
            }
            self::savePendingBackupState((string) $pendingId);
        }
        foreach($servers as $id){
            $id = (string) $id;
            $info = self::serverInfo($id);
            if(!is_array($info)){
                continue;
            }
            $settings = self::autoBackupSettings($info);
            if(!$settings['enabled'] || self::moveLockInfo($id) !== null){
                continue;
            }

            if($settings['days'] === []){
                continue;
            }
            $slot = self::lastAutoBackupSlot((string) $settings['time'], $settings['days']);
            if($slot === null){
                if(!isset(self::$invalidBackupTimeWarned[$id])){
                    self::$invalidBackupTimeWarned[$id] = true;
                    mklog(2, "Server " . $id . " has an invalid autoBackup time, it should be like \"04:00\"");
                }
                continue;
            }

            // A quick look whether a backup is due, which doesn't touch the file most of the time.
            $state = self::loadBackupState($id, false);
            if($state === null){
                continue; // can't tell just now, asked again in 30 seconds
            }
            if(is_int($state['lastSlot'] ?? null) && $state['lastSlot'] >= $slot){
                continue;
            }
            // Due (or not seen before): decided by the file as it is now, never by a copy that could be out of date.
            $state = self::loadBackupState($id, true);
            if($state === null){
                continue;
            }
            $lastSlot = $state['lastSlot'] ?? null;
            if(!is_int($lastSlot)){
                self::setAutoBackupState($id, "lastSlot", $slot);
                self::manager_note($id, 1, "Automatic backups start from the next backup time");
                continue;
            }
            if($lastSlot >= $slot){
                continue;
            }
            self::setAutoBackupState($id, "lastSlot", $slot);

            if(isset(self::$backupJobs[$id])){
                continue; // already being backed up
            }

            $running = isset(self::$serverStats[$id]) && self::$serverStats[$id]['state'] !== "stopped";
            if($settings['skipIfUnused'] && !$running && ($state['usedSinceBackup'] ?? true) === false){
                self::manager_note($id, 1, "Skipping the automatic backup, the server hasn't been started since its last backup");
                continue;
            }

            $delay = $running ? max(0, (int) round((float) $settings['warnPlayersMinutes'] * 60)) : 0;
            self::$backupJobs[$id] = self::newBackupJob(self::backupName("auto"), true, $delay);
            self::manager_note($id, 1, "Automatic backup queued");
            if($delay > 0 && self::$serverStats[$id]['state'] === "online"){
                self::manager_sendBackupWarnings($id, $delay);
            }
        }
    }
    /**
     * A backup job. It waits until startAt (warning players if the server is running), then stops the server if needed,
     * backs it up and starts it again. Only the stopping and backing up is done one server at a time.
     *
     * @param string $name The backup name.
     * @param boolean $auto Whether it is an automatic backup, which old automatic backups are tidied up after.
     * @param integer $delaySeconds How long until the server is stopped and backed up.
     * @param string $message A message to players instead of the first standard warning, "" for the standard one.
     */
    private static function newBackupJob(string $name, bool $auto, int $delaySeconds, string $message="", string $kind="backup"):array{
        return [
            'kind' => $kind,         // backup, restart (stop and start again, without a backup), restore (see the queueRestore action) or update (see the queueUpdate action)
            'name' => $name,
            'auto' => $auto,
            'message' => $message,
            'startAt' => time() + max(0, $delaySeconds),
            'phase' => "waiting",    // waiting (until startAt), queued (for another server's backup), stopping, backup, for restores restoring (extracting) and cleaning (deleting the old files), and for updates updating
            'phaseSince' => time(),
            'firstWarningLeft' => null,
            'warnedAt' => [],
            'waitNoted' => false,
            'restartAfter' => false,
            'warnOnly' => true       // The wait is to warn players, so a server stopped meanwhile goes ahead straight away. False for queueBackup's delaySeconds.
        ];
    }
    /**
     * The server id whose backup is stopping or backing up, or null. Only one server does that at a time.
     */
    private static function busyBackupJob():?string{
        foreach(self::$backupJobs as $id => $job){
            $backsUp = in_array($job['kind'] ?? "backup", ["backup", "restore"], true) || (($job['kind'] ?? "") === "update" && $job['backupFirst']);
            if($backsUp && in_array($job['phase'], ["stopping", "backup", "restoring", "cleaning"], true)){
                return (string) $id;
            }
        }
        return null;
    }
    /**
     * A server's backup job for showing to people, or null if it has none.
     */
    private static function backupJobSummary(string $id):?array{
        if(!isset(self::$backupJobs[$id])){
            return null;
        }
        $job = self::$backupJobs[$id];
        $busy = self::busyBackupJob();
        return [
            'kind' => $job['kind'] ?? "backup",
            'name' => $job['name'],
            'auto' => $job['auto'],
            'phase' => $job['phase'],
            'message' => $job['message'],
            'startAt' => $job['startAt'],
            'secondsLeft' => max(0, $job['startAt'] - time()),
            'waitingForAnotherBackup' => $job['phase'] === "queued" && $busy !== null && $busy !== $id,
            'backupFirst' => $job['backupFirst'] ?? null,
            'beforeName' => $job['beforeName'] ?? null
        ];
    }
    /**
     * Moves every backup job along.
     */
    private static function manager_runBackupJobs():void{
        foreach(array_keys(self::$backupJobs) as $id){
            $id = (string) $id;
            if(isset(self::$backupJobs[$id])){
                self::manager_runBackupJob($id);
            }
        }
    }
    private static function manager_runBackupJob(string $id):void{
        self::manager_run($id, "thisIsNotAnAction"); // update the server's state
        if(!isset(self::$serverStats[$id])){
            self::manager_finishBackupJob($id, false, "The server could not be found");
            return;
        }
        $job = &self::$backupJobs[$id];
        $state = self::$serverStats[$id]['state'];

        if($job['phase'] === "waiting"){
            $left = $job['startAt'] - time();
            // The wait was to warn players, and the server has been stopped since, so there is nobody to warn.
            if($left > 0 && ($job['warnOnly'] ?? false) && $state === "stopped" && ($job['kind'] ?? "backup") !== "restart"){
                $left = 0;
            }
            if($left > 0){
                if($state === "online"){
                    self::manager_sendBackupWarnings($id, $left);
                }
                return;
            }
            $job['phase'] = "queued";
            $job['phaseSince'] = time();
        }

        if($job['phase'] === "queued"){
            // Only one server is stopped and backed up at a time. Restarts, and updates without a backup, don't wait for that.
            $waits = !in_array($job['kind'] ?? "backup", ["restart", "update"], true) || (($job['kind'] ?? "") === "update" && $job['backupFirst']);
            $busy = $waits ? self::busyBackupJob() : null;
            if($busy !== null && $busy !== $id){
                if(!$job['waitNoted']){
                    $job['waitNoted'] = true;
                    self::manager_note($id, 1, "Waiting for the backup of server " . $busy . " to finish");
                    if($state === "online" && $job['warnedAt'] !== [] && self::canSay($id)){
                        self::manager_sendCommandToServer($id, "say The backup is waiting for another server's backup to finish");
                    }
                }
                return;
            }

            if($state === "stopped"){
                if(($job['kind'] ?? "backup") === "restart"){
                    // Nothing to stop, so it is just started.
                    $job['restartAfter'] = true;
                    self::manager_finishBackupJob($id, true, "");
                    return;
                }
                self::manager_startBackupJobBackup($id);
            }
            elseif($state === "online"){
                $stop = self::manager_run($id, "stop");
                if(empty($stop['success'])){
                    self::manager_finishBackupJob($id, false, "Failed to stop the server: " . ($stop['error'] ?? "unknown error"));
                    return;
                }
                $job['restartAfter'] = true;
                $job['phase'] = "stopping";
                $job['phaseSince'] = time();
            }
            // Starting, being stopped by someone, or another kind of backup running: wait for it.
            return;
        }

        if($job['phase'] === "stopping"){
            if($state === "stopped"){
                if(($job['kind'] ?? "backup") === "restart"){
                    self::manager_finishBackupJob($id, true, "");
                    return;
                }
                self::manager_startBackupJobBackup($id);
            }
            elseif(time() - $job['phaseSince'] > 600){
                $job['restartAfter'] = false;
                self::manager_finishBackupJob($id, false, "The server didn't stop within 10 minutes");
            }
            return;
        }

        if($job['phase'] === "backup" && $state === "stopped"){
            $exit = self::$localServerStats[$id]['lastBackupExit'] ?? null;
            if(($job['kind'] ?? "backup") === "restore"){
                if($exit !== 0){
                    self::manager_finishBackupJob($id, false, "The backup before restoring failed (" . var_export($exit, true) . "), nothing was restored");
                    return;
                }
                self::manager_note($id, 1, "Backed up as " . $job['beforeName'] . " before restoring");
                self::manager_startRestoreExtract($id);
            }
            elseif(($job['kind'] ?? "backup") === "update"){
                if($exit !== 0){
                    self::manager_finishBackupJob($id, false, "The backup before updating failed (" . var_export($exit, true) . "), the server wasn't updated");
                    return;
                }
                self::manager_note($id, 1, "Backed up as " . $job['beforeName'] . " before updating");
                self::manager_startUpdate($id);
            }
            else{
                self::manager_finishBackupJob($id, $exit === 0, $exit === 0 ? "" : "The backup process failed (" . var_export($exit, true) . ")");
            }
            return;
        }

        if($job['phase'] === "updating"){
            $status = is_resource($job['updateProc'] ?? null) ? proc_get_status($job['updateProc']) : ['running' => false];
            if($status['running']){
                if(time() - $job['phaseSince'] > self::UPDATE_TIMEOUT_SECONDS){
                    $pid = is_int($status['pid'] ?? null) ? $status['pid'] : null;
                    if(!($pid !== null && sysenv::killProcess($pid, true))){
                        proc_terminate($job['updateProc']);
                    }
                    self::writeFileSafely(self::updateStateFile($id), (string) json_encode(['status' => "done", 'startedAt' => $job['phaseSince'], 'result' => null]));
                    self::manager_finishBackupJob($id, false, "Installing the update took over " . self::durationText(self::UPDATE_TIMEOUT_SECONDS) . " so it was stopped, see " . self::updateLogFile($id) . " and installer.log in the server's folder. If the server doesn't start, restore the backup made before updating");
                }
                return;
            }
            if(is_resource($job['updateProc'] ?? null)){
                proc_close($job['updateProc']);
            }
            $job['updateProc'] = null;
            $state = json_decode((string) @file_get_contents(self::updateStateFile($id)), true);
            $result = is_array($state) && ($state['status'] ?? null) === "done" && is_array($state['result'] ?? null) ? $state['result'] : null;
            if($result === null){
                self::manager_finishBackupJob($id, false, "The update process stopped without saying how it went, see " . self::updateLogFile($id));
                return;
            }
            // Installer errors say which log to look at, others are explained in the update process's own output.
            $error = (string) $result['error'];
            if(!$result['success'] && !str_contains($error, " see ")){
                $error .= ". What the update process did is in " . self::updateLogFile($id);
            }
            self::manager_finishBackupJob($id, (bool) $result['success'], $error, is_array($result['warnings'] ?? null) ? $result['warnings'] : []);
            return;
        }

        if($job['phase'] === "restoring"){
            $status = is_resource($job['restoreProc'] ?? null) ? proc_get_status($job['restoreProc']) : ['running' => false];
            if($status['running']){
                return;
            }
            // The exit code is only known the first time the process is seen to have finished. 1 is a warning that doesn't stop 7zip or RAR extracting.
            $exit = is_int($status['exitcode'] ?? null) ? $status['exitcode'] : -1;
            if(is_resource($job['restoreProc'] ?? null)){
                proc_close($job['restoreProc']);
            }
            $job['restoreProc'] = null;
            self::manager_finishRestoreExtract($id, $exit);
            return;
        }

        if($job['phase'] === "cleaning"){
            // The replaced files (or a failed restore's extracted ones), a bit at a time.
            foreach($job['deleteDirs'] as $i => $dir){
                $deleted = is_dir($dir) ? self::deleteSome($dir, 1.0) : true;
                if($deleted === false){
                    return;
                }
                if($deleted === null){
                    $job['result'][2][] = "Some files couldn't be deleted from " . $dir . ", delete it when they aren't in use";
                }
                unset($job['deleteDirs'][$i]);
            }
            self::$serverStats[$id]['state'] = "stopped";
            [$success, $error, $warnings] = $job['result'];
            self::manager_finishBackupJob($id, $success, $error, $warnings);
        }
    }
    /**
     * Updates a stopped server for its update job: types made with an installer in a separate process (see updateWorker()), others straight away.
     */
    private static function manager_startUpdate(string $id):void{
        $job = &self::$backupJobs[$id];
        if(!$job['installer']){
            $result = self::updateServerResult($id, $job['version']);
            self::manager_finishBackupJob($id, $result['success'], $result['success'] ? "" : $result['error'], $result['warnings']);
            return;
        }

        $stateFile = self::updateStateFile($id);
        $log = self::updateLogFile($id);
        if($stateFile === "" || $log === ""){
            self::manager_finishBackupJob($id, false, "The folder for updates couldn't be made, the server wasn't updated");
            return;
        }
        if(!self::writeFileSafely($stateFile, (string) json_encode(['status' => "running", 'startedAt' => time(), 'version' => $job['version']]))){
            self::manager_finishBackupJob($id, false, $stateFile . " couldn't be written, the server wasn't updated");
            return;
        }
        $job['updateProc'] = @proc_open(
            [PHP_BINARY, "cli.php", "command", "timetest mcservers::updateWorker('" . $id . "');", "no-loop", "true"],
            [0 => ['file', self::nullDevice(), 'r'], 1 => ['file', $log, 'w'], 2 => ['redirect', 1]],
            $pipes,
            getcwd()
        );
        if(!is_resource($job['updateProc'])){
            @unlink($stateFile);
            self::manager_finishBackupJob($id, false, "Failed to start the process that installs the update, the server wasn't updated");
            return;
        }
        $job['phase'] = "updating";
        $job['phaseSince'] = time();
        self::$serverStats[$id]['state'] = "updating";
        self::manager_note($id, 1, "Installing " . $job['name'] . ", this can take a few minutes");
    }
    /**
     * Installs an update, in a process of its own started by the server manager (see the queueUpdate action), so the manager and
     * communicator carry on while an installer runs. What to install, and how it went, is in the server's file in the updating folder.
     * @internal
     */
    public static function updateWorker(string $id):void{
        $stateFile = self::validateId($id, false) ? self::updateStateFile($id) : "";
        $state = $stateFile !== "" ? json_decode((string) @file_get_contents($stateFile), true) : null;
        if(!is_array($state) || ($state['status'] ?? null) !== "running" || !is_array($state['version'] ?? null)){
            mklog(2, "There is no update of server " . $id . " to install");
            return;
        }
        mklog(1, "Updating server " . $id . " to " . json_encode($state['version']));
        $result = self::updateServerResult($id, $state['version']);
        mklog($result['success'] ? 1 : 2, $result['success'] ? "Updated server " . $id : "Failed to update server " . $id . ": " . $result['error']);
        $state['status'] = "done";
        $state['finishedAt'] = time();
        $state['result'] = $result;
        if(!self::writeFileSafely($stateFile, (string) json_encode($state))){
            mklog(3, "Failed to save how updating server " . $id . " went to " . $stateFile);
        }
    }
    /**
     * The update a process is installing for a server, or null if none is. An update that has been running for longer than an update
     * can take is taken to have been stopped along the way.
     */
    private static function updateLockInfo(string $id):?array{
        $file = self::updateStateFile($id, false);
        if($file === "" || !is_file($file)){
            return null;
        }
        $state = json_decode((string) @file_get_contents($file), true);
        if(!is_array($state) || ($state['status'] ?? null) !== "running" || time() - (int) ($state['startedAt'] ?? 0) > self::UPDATE_TIMEOUT_SECONDS){
            return null;
        }
        return $state;
    }
    /**
     * The file saying which update a server's update process is installing and how it went, in the servers' updating folder.
     *
     * @param boolean $make Make the updating folder if it isn't there.
     * @return string The path, or "" if the folder couldn't be found or made.
     */
    private static function updateStateFile(string $id, bool $make=true):string{
        $dir = self::serverDir();
        if(!is_string($dir)){
            return "";
        }
        $dir = self::joinPath($dir, "updating");
        if($make && !self::ensureDir($dir)){
            return "";
        }
        return self::joinPath($dir, $id . ".json");
    }
    /**
     * The update process's output, next to its state file.
     */
    private static function updateLogFile(string $id):string{
        $file = self::updateStateFile($id);
        return $file === "" ? "" : substr($file, 0, -strlen(".json")) . ".log";
    }
    /**
     * A restore's folders: [where the backup is extracted to, where the replaced files are moved to], next to the servers in a restoring folder.
     */
    private static function restoreDirs(string $id):array|false{
        $serversDir = self::serverDir();
        if(!is_string($serversDir) || !self::ensureDir(self::joinPath($serversDir, "restoring"))){
            return false;
        }
        return [self::joinPath($serversDir, "restoring", $id . "-new"), self::joinPath($serversDir, "restoring", $id . "-old")];
    }
    /**
     * Starts extracting the backup being restored, in the background, next to the server's files.
     */
    private static function manager_startRestoreExtract(string $id):void{
        $job = &self::$backupJobs[$id];
        $backupsPath = self::settingPath("backupsPath");
        $archive = is_string($backupsPath) ? (self::backupArchive(self::joinPath($backupsPath, $id), $job['name']) ?? "") : "";
        $dirs = self::restoreDirs($id);
        if($archive === "" || $dirs === false){
            self::manager_finishBackupJob($id, false, "The backup or its folders couldn't be found, nothing was restored");
            return;
        }
        [$new, $old] = $dirs;
        // Left by a restore that didn't finish, the server's files are in place either way.
        foreach([$new, $old] as $dir){
            if(is_dir($dir) && self::deleteSome($dir, 10.0) !== true){
                self::manager_finishBackupJob($id, false, $dir . " is left from an earlier restore and couldn't be deleted, nothing was restored");
                return;
            }
        }
        $free = @disk_free_space(dirname($new));
        $needs = (int) filesize($archive) + 536870912;
        if(is_float($free) && $free < $needs){
            self::manager_finishBackupJob($id, false, "There isn't enough free space to extract the backup: it needs at least " . self::bytesText($needs) . " and there is " . self::bytesText((int) $free) . ", nothing was restored");
            return;
        }
        if(!self::ensureDir($new)){
            self::manager_finishBackupJob($id, false, "A folder to extract the backup to couldn't be made, nothing was restored");
            return;
        }

        $properties = self::parseServerPropertiesFile($id);
        $job['propertiesBefore'] = is_array($properties) ? ['server-port' => $properties['server-port'] ?? null, 'server-ip' => $properties['server-ip'] ?? null] : null;

        // 7zip for 7z backups, RAR (or unrar, or 7zip with RAR support) for older rar ones.
        $command = self::backupExtractCommand($archive, $new);
        if(is_array($command)){
            self::manager_finishBackupJob($id, false, $command['error'] . ", nothing was restored");
            return;
        }
        $job['restoreType'] = strtolower(pathinfo($archive, PATHINFO_EXTENSION));
        $job['restoreProc'] = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', self::nullDevice(), 'w'], 2 => ['file', self::nullDevice(), 'w']], $pipes);
        if(!is_resource($job['restoreProc'])){
            self::manager_finishBackupJob($id, false, "Failed to start extracting the backup, nothing was restored");
            return;
        }
        foreach($pipes as $pipe){
            @fclose($pipe);
        }
        $job['phase'] = "restoring";
        $job['phaseSince'] = time();
        self::$serverStats[$id]['state'] = "restoring";
        self::manager_note($id, 1, "Extracting backup " . $job['name']);
    }
    /**
     * Swaps the extracted backup in for the server's files once 7zip or RAR has finished, then deletes the replaced ones.
     */
    private static function manager_finishRestoreExtract(string $id, int $exit):void{
        $job = &self::$backupJobs[$id];
        [$new, $old] = self::restoreDirs($id) ?: ["", ""];
        $failed = function(string $error) use (&$job, $new):void{
            $job['phase'] = "cleaning";
            $job['phaseSince'] = time();
            $job['deleteDirs'] = [$new];
            $job['result'] = [false, $error . ", the server wasn't changed", []];
        };
        if($exit > 1){
            // RAR's 5 and 9 are write errors, 7zip has 2 for every fatal error, a full disk included.
            $rar = ($job['restoreType'] ?? "rar") === "rar";
            $failed("Extracting the backup failed (" . ($rar ? "RAR" : "7zip") . " exit code " . $exit . (($rar ? in_array($exit, [5, 9], true) : $exit === 2) ? ", is the disk full?" : "") . ")");
            return;
        }

        // Backups have the server's folder at the top. Ones made another way may have its files there instead.
        $root = null;
        $entries = array_values(array_diff(scandir($new) ?: [], [".", ".."]));
        if(count($entries) === 1 && is_file(self::joinPath($new, $entries[0], "mcserversInfo.json"))){
            $root = self::joinPath($new, $entries[0]);
        }
        elseif(is_file(self::joinPath($new, "mcserversInfo.json"))){
            $root = $new;
        }
        if($root === null){
            $failed("The backup doesn't have a server in it, it may be damaged");
            return;
        }

        $serverDir = (string) self::serverDir($id);
        if(!@rename($serverDir, $old)){
            $failed("The server's files couldn't be moved out of the way, is a file in its folder open?");
            return;
        }
        if(!@rename($root, $serverDir)){
            @rename($old, $serverDir);
            $failed("The backup couldn't be put in place of the server's files");
            return;
        }
        unset(self::$serverPropertiesCache[$id]);
        self::manager_readNewLogLines(self::joinPath($serverDir, "logs", "latest.log"), false, true);
        self::manager_note($id, 1, "Restored backup " . $job['name']);

        $warnings = [];
        // The restored files aren't the latest backup, so the next automatic backup isn't skipped as unused.
        self::setAutoBackupState($id, "usedSinceBackup", true);
        if(!$job['keepBackup']){
            $backupsPath = self::settingPath("backupsPath");
            $archive = is_string($backupsPath) ? (self::backupArchive(self::joinPath($backupsPath, $id), $job['name']) ?? "") : "";
            if($archive === "" || !@unlink($archive)){
                $warnings[] = "Backup " . $job['name'] . " couldn't be deleted";
            }
        }
        // Settings proxies rely on that may be different in the backup.
        $properties = self::parseServerPropertiesFile($id);
        if(is_array($job['propertiesBefore'] ?? null) && is_array($properties)){
            foreach(['server-port' => "port", 'server-ip' => "server-ip"] as $key => $label){
                $before = $job['propertiesBefore'][$key];
                $after = $properties[$key] ?? null;
                if($before !== null && $after !== $before){
                    $warnings[] = "Its " . $label . " is " . ($after === "" || $after === null ? "blank" : $after) . " in the backup, it was " . ($before === "" ? "blank" : $before) . ". If a proxy sends players to it, check the proxy's setup checks";
                }
            }
        }

        $job['phase'] = "cleaning";
        $job['phaseSince'] = time();
        $job['deleteDirs'] = [$old, $new];
        $job['result'] = [true, "", $warnings];
    }
    /**
     * Warns players before a backup: the job's message (or a standard one) the first time, then at 30, 10, 5 and 1 minutes and 10 seconds.
     */
    private static function manager_sendBackupWarnings(string $id, int $left):void{
        $job = &self::$backupJobs[$id];
        // Proxies have no "say" command, players there can't be warned without a plugin.
        if(!self::canSay($id)){
            $job['firstWarningLeft'] = $job['firstWarningLeft'] ?? $left;
            return;
        }

        if($job['firstWarningLeft'] === null){
            $job['firstWarningLeft'] = $left;
            self::manager_sendCommandToServer($id, "say " . ($job['message'] !== "" ? $job['message'] : self::restartWarning($job) . self::durationText(self::roundedSeconds($left))));
            return;
        }

        foreach([1800, 600, 300, 60, 10] as $at){
            if($left <= $at && $at < $job['firstWarningLeft'] && !in_array($at, $job['warnedAt'], true)){
                $job['warnedAt'][] = $at;
                self::manager_sendCommandToServer($id, "say " . self::restartWarning($job) . self::durationText($at));
                break;
            }
        }
    }
    /**
     * Whether players on a server can be messaged with its "say" command, proxies have none.
     */
    private static function canSay(string $id):bool{
        $info = self::serverInfo($id);
        return !in_array($info['version']['type'] ?? "", ["velocity", "waterfall"], true);
    }
    private static function restartWarning(array $job):string{
        return match($job['kind'] ?? "backup"){
            "restart" => "The server is restarting in ",
            "restore" => "The server is restarting to restore a backup in ",
            "update" => "The server is restarting to update in ",
            default => "The server is restarting for a backup in "
        };
    }
    private static function manager_startBackupJobBackup(string $id):void{
        $kind = self::$backupJobs[$id]['kind'] ?? "backup";
        if($kind === "restore" || $kind === "update"){
            if(!self::$backupJobs[$id]['backupFirst']){
                if($kind === "restore"){
                    self::manager_startRestoreExtract($id);
                }
                else{
                    self::manager_startUpdate($id);
                }
                return;
            }
            // A backup by hand of the server as it is now, just in case.
            $before = self::backupName("manual");
            self::$backupJobs[$id]['beforeName'] = $before;
            $result = self::manager_run($id, "backup", $before);
            if(empty($result['success'])){
                self::manager_finishBackupJob($id, false, $kind === "restore"
                    ? "Failed to back up the server before restoring, nothing was restored: " . ($result['error'] ?? "unknown error")
                    : "Failed to back up the server before updating, it wasn't updated: " . ($result['error'] ?? "unknown error"));
                return;
            }
            self::$backupJobs[$id]['phase'] = "backup";
            self::$backupJobs[$id]['phaseSince'] = time();
            return;
        }
        $result = self::manager_run($id, "backup", self::$backupJobs[$id]['name']);
        if(empty($result['success'])){
            self::manager_finishBackupJob($id, false, "Failed to start the backup: " . ($result['error'] ?? "unknown error"));
            return;
        }
        self::$backupJobs[$id]['phase'] = "backup";
        self::$backupJobs[$id]['phaseSince'] = time();
    }
    private static function manager_finishBackupJob(string $id, bool $success, string $error, array $warnings=[]):void{
        $job = self::$backupJobs[$id];
        unset(self::$backupJobs[$id]);
        if((($job['kind'] ?? "backup") === "restore" && (self::$serverStats[$id]['state'] ?? "") === "restoring") || (($job['kind'] ?? "backup") === "update" && (self::$serverStats[$id]['state'] ?? "") === "updating")){
            self::$serverStats[$id]['state'] = "stopped";
        }
        if(is_resource($job['updateProc'] ?? null)){
            proc_close($job['updateProc']);
        }

        self::$backupResults[$id] = [
            'kind' => $job['kind'] ?? "backup",
            'name' => $job['name'],
            'success' => $success,
            'error' => $error,
            'warnings' => $warnings,
            'beforeName' => $job['beforeName'] ?? null,
            'time' => time()
        ];

        if(($job['kind'] ?? "backup") === "restart"){
            // Nothing to report, starting it again below is the rest of the job.
        }
        elseif(($job['kind'] ?? "backup") === "restore"){
            if($success){
                foreach($warnings as $warning){
                    self::manager_note($id, 2, $warning);
                }
            }
            else{
                self::manager_note($id, 3, "Restoring backup " . $job['name'] . " failed: " . $error);
            }
        }
        elseif(($job['kind'] ?? "backup") === "update"){
            if($success){
                self::manager_note($id, 1, "Updated to " . $job['name']);
                foreach($warnings as $warning){
                    self::manager_note($id, 2, $warning);
                }
            }
            else{
                self::manager_note($id, 3, "Updating to " . $job['name'] . " failed: " . $error);
            }
        }
        elseif($success){
            self::manager_note($id, 1, "Backup " . $job['name'] . " finished");
            if($job['auto']){
                $info = self::serverInfo($id);
                self::pruneAutoBackups($id, self::autoBackupSettings(is_array($info) ? $info : []));
            }
        }
        else{
            self::manager_note($id, 3, "Backup " . $job['name'] . " failed: " . $error);
        }

        if($job['restartAfter']){
            $start = self::manager_run($id, "start");
            if(empty($start['success'])){
                self::manager_note($id, 3, "Failed to start the server again after the backup: " . ($start['error'] ?? "unknown error"));
            }
        }
    }
    /**
     * Records a finished backup process, from a backup job or the backup action.
     */
    private static function manager_backupProcessFinished(string $id, bool $success):void{
        $name = self::$localServerStats[$id]['backupName'] ?? null;
        $file = self::$localServerStats[$id]['backupFile'] ?? null;

        if(!$success){
            // A half made archive isn't a backup.
            if(is_string($file)){
                @unlink($file);
            }
            return;
        }

        self::setAutoBackupState($id, "usedSinceBackup", false);
        if(is_string($name)){
            self::setAutoBackupState($id, "latest", $name);
        }
    }
    /**
     * Moves a server's new console output into its console history, which keeps the latest 1000 lines.
     */
    private static function manager_drainOutput(string $id):void{
        $output = self::$serverStats[$id]['newoutput'] ?? "";
        if($output === ""){
            return;
        }
        self::$serverStats[$id]['newoutput'] = "";

        if(!isset(self::$consoleBuffers[$id]['lines'])){
            self::$consoleBuffers[$id] = ['lines' => [], 'first' => 1, 'legacyCursor' => self::$consoleBuffers[$id]['legacyCursor'] ?? 0];
        }
        $buffer = &self::$consoleBuffers[$id];
        foreach(explode("\n", rtrim($output, "\n")) as $line){
            $buffer['lines'][] = $line;
        }

        $excess = count($buffer['lines']) - 1000;
        if($excess > 0){
            array_splice($buffer['lines'], 0, $excess);
            $buffer['first'] += $excess;
        }
    }
    /**
     * The console lines after line number $since, and the number to ask from next time.
     * Lines are numbered from 1 since the manager started, so a number past the end (the manager restarted) starts again.
     */
    private static function manager_consoleSince(string $id, int $since):array{
        $lines = self::$consoleBuffers[$id]['lines'] ?? [];
        $first = self::$consoleBuffers[$id]['first'] ?? 1;
        $next = $first + count($lines);

        $start = ($since > $next) ? $first : max($since, $first);
        return [
            'lines' => $start >= $next ? [] : array_slice($lines, $start - $first),
            'cursor' => $next
        ];
    }
    /**
     * Shows a manager message in a server's console.
     */
    private static function manager_note(string $id, int $type, string $text):void{
        $message = self::manager_message($type, $text, $id);
        if(isset(self::$serverStats[$id])){
            self::$serverStats[$id]['newoutput'] .= $message;
        }
    }
    /**
     * A time to tell people, rounded so it reads well: whole minutes from a minute and a half, otherwise to 5 seconds.
     */
    private static function roundedSeconds(int $seconds):int{
        if($seconds >= 90){
            return (int) round($seconds / 60) * 60;
        }
        if($seconds >= 55){
            return 60;
        }
        return max(1, (int) round($seconds / 5) * 5);
    }
    private static function durationText(int $seconds):string{
        if($seconds >= 60 && $seconds % 60 === 0){
            $minutes = intdiv($seconds, 60);
            return $minutes . " minute" . ($minutes === 1 ? "" : "s");
        }
        return $seconds . " second" . ($seconds === 1 ? "" : "s");
    }

    //Server management
    /**
     * Tells the server manager to create a backup of the specified server. This function waits until the backup is complete to return if it is able to start the backup.
     *
     * @param string $id The id of the server.
     * @param string $backupName The name of the backup, or empty string for no backup name.
     * @param boolean $overwrite Weather to overwrite any backup with the same name.
     * @return boolean Weather the backup was successful or not.
     */
    public static function backupServer(string $id, string $backupName="", bool $overwrite=false):bool{
        if(!self::validateId($id,false)){
            mklog(2, "Failed to backup due to invalid server id");
            return false;
        }

        if($backupName === ""){
            $backupName = self::backupName("manual");
        }
        if(!self::validBackupName($backupName)){
            mklog(2, "Invalid backup name " . $backupName . ", backup not created");
            return false;
        }

        $backupsPath = self::settingPath("backupsPath");
        if(!is_string($backupsPath)){
            mklog(2, "Failed to read backupsPath setting, backup not created");
            return false;
        }

        if(self::backupArchive(self::joinPath($backupsPath, $id), $backupName) !== null && !$overwrite){
            mklog(2,'The backup ' . $backupName . ' for server ' . $id . ' already exists, backup not created');
            return false;
        }

        // The manager stops a running server (with a short warning to players), backs it up and starts it again.
        $queued = self::manage($id, "queueBackup", ['name' => $backupName, 'warnSeconds' => 10]);
        if(!is_array($queued) || empty($queued['success'])){
            mklog(2, 'Failed to start backup ' . $backupName . ' for server ' . $id);
            return false;
        }
        mklog(1, "Backing up server " . $id . " as " . $backupName . ", if it is running it is stopped for the backup and started again afterwards");

        while(true){
            sleep(2);
            $status = self::manage($id, "backupStatus");
            if(!is_array($status) || empty($status['success'])){
                mklog(2, "Lost contact with the manager while waiting for backup " . $backupName . " of server " . $id);
                return false;
            }
            if(!is_array($status['job']) || $status['job']['name'] !== $backupName){
                break;
            }
        }

        $result = $status['lastResult'];
        if(!is_array($result) || $result['name'] !== $backupName){
            mklog(2, "Backup " . $backupName . " of server " . $id . " finished but its result is unknown");
            return false;
        }
        if(!$result['success']){
            mklog(2, "Backup " . $backupName . " of server " . $id . " failed: " . $result['error']);
            return false;
        }
        return true;
    }
    /**
     * Asks the server manager to start a server.
     *
     * @param string $id The id for the server.
     * @return boolean Weather the server is now starting or not.
     */
    public static function start(string $id):bool{
        return self::manageSuccess($id, "start");
    }
    /**
     * Asks the server manager to stop a server.
     *
     * @param string $id The id of the server.
     * @return boolean Weather the server is now stopping.
     */
    public static function stop(string $id):bool{
        return self::manageSuccess($id,"stop");
    }
    /**
     * Adds a server to the main servers list.
     *
     * @param string $id The id of the server.
     * @return boolean Indicates success.
     */
    public static function addMainServer(string $id):bool{
        if(!self::validateId($id,false)){
            return false;
        }

        $servers = settings::read('mainServers');
        if(!is_array($servers)){
            mklog(1, "Main servers list doesnt exist, creating it");
            $servers = [];
        }

        if(in_array($id, $servers)){
            return true;
        }

        $servers[] = $id;

        return settings::set('mainServers', $servers, true);
    }
    /**
     * Removes a server from the main servers list.
     *
     * @param string $id The id of the server.
     * @return boolean Indicates success.
     */
    public static function removeMainServer(string $id):bool{
        if(!self::validateId($id,false)){
            return false;
        }
        
        $servers = settings::read('mainServers');
        if(!is_array($servers)){
            mklog(1, "Main servers list doesnt exist");
            return false;
        }

        foreach($servers as $index => $server){
            if($server == $id){
                unset($servers[$index]);
            }
        }
        
        return settings::set('mainServers', array_values($servers), true);
    }
    /**
     * Sends a minecraft server console command to a server.
     *
     * @param string $id The id of the server.
     * @param string $command The minecraft command to send to the server.
     * @return boolean Indicates success.
     */
    public static function sendCommand(string $id, string $command):bool{
        return self::manageSuccess($id, "sendCommand", $command);
    }
    /**
     * Deletes a minecraft server.
     * Deleting is actually moving it to the deleted folder.
     *
     * @param string $id The id of the server.
     * @param boolean $silent Weather to pre aggree to the are you sure prompt.
     * @return boolean Indicates success.
     */
    public static function deleteServer(string $id, bool $silent=false):bool{
        self::$lastDeleteError = "";
        if(!self::validateId($id,false)){
            return self::deleteFailed("Server " . $id . " doesn't exist");
        }
        
        $go = $silent;
        if(!$go){
            echo "Are you sure you want to delete server " . $id . "?";
            $go = user_input::yesNo();
        }

        if(!$go){
            return false;
        }
        if(self::updateLockInfo($id) !== null){
            return self::deleteFailed("Unable to delete server " . $id . " as it is being updated");
        }

        $status = self::serverStatus($id);
        if(!is_string($status)){
            mklog(2, "Failed to get server status");
        }
        else{
            if($status !== "stopped"){
                if($status !== "online"){
                    return self::deleteFailed("Unable to delete server as it is doing things");
                }

                if(!self::stop($id)){
                    return self::deleteFailed("Failed to send stop command to server");
                }

                $start = time();
                while(self::serverStatus($id) !== "stopped"){
                    if(time() - $start > 20){
                        return self::deleteFailed("The server did not stop in time");
                    }

                    sleep(2);
                }
            }
        }

        mklog(1, 'Deleting server ' . $id);

        $serversDir = self::serverDir();
        if(!is_string($serversDir)){
            return self::deleteFailed('Failed to read serversDir setting');
        }

        if(!self::ensureDir(self::joinPath($serversDir, "deleted"))){
            return self::deleteFailed('Failed to make deleted folder');
        }

        $info = self::serverInfo($id);
        // Something that has a file in the folder open stops it being moved on Windows, such as a virus scanner looking at new files,
        // so it is tried for a few seconds.
        $moved = false;
        for($try = 0; $try < 10 && !$moved; $try++){
            if($try > 0){
                sleep(1);
            }
            $moved = @rename(self::joinPath($serversDir, $id), self::joinPath($serversDir, "deleted", $id . "-" . time()));
        }
        if(!$moved){
            $why = (string) (error_get_last()['message'] ?? "");
            return self::deleteFailed("Server " . $id . "'s folder couldn't be moved to the deleted folder" . (str_contains($why, "denied") || str_contains($why, "code: 5") || str_contains($why, "code: 32")
                ? ", something has a file or folder in it open. Close any File Explorer, terminal or editor windows that are in it, check in Task Manager that no java.exe of the server is still running, and try again"
                : ($why !== "" ? ": " . preg_replace('/^rename\(.*?\): /', '', $why) : "")));
        }

        self::forgetServerMemory($id);
        // The id isn't given to a new server until it is freed, see listRetiredServers(). The main PC keeps the list for every PC.
        if(!self::$forMainPc){
            self::retireId($id, is_array($info) ? ['name' => $info['name'] ?? "", 'type' => $info['version']['type'] ?? "", 'version' => $info['version']['version'] ?? ""] : [], "");
        }

        return true;
    }
    private static $lastDeleteError = "";
    private static function deleteFailed(string $error):bool{
        self::$lastDeleteError = $error;
        mklog(2, $error);
        return false;
    }
    /**
     * Deletes a server without asking, like deleteServer(), saying why if it couldn't.
     *
     * @return array ['success' => bool, 'error'].
     */
    public static function deleteServerResult(string $id):array{
        $deleted = self::deleteServer($id, true);
        return ['success' => $deleted, 'error' => $deleted ? "" : (self::$lastDeleteError !== "" ? self::$lastDeleteError : "The server couldn't be deleted")];
    }
    /**
     * Forgets what this PC's server manager knows about a server that has gone (its console, its last backup and update results...)
     * and its files in the updating and creating folders, so a new server given its id starts afresh.
     * @internal
     */
    public static function forgetServerMemory(string $id):bool{
        if(preg_match('/^\d{3}$/', $id) !== 1 || self::validateId($id, false)){
            return false;
        }
        unset(self::$localServerStats[$id], self::$serverStats[$id], self::$serverPropertiesCache[$id], self::$consoleBuffers[$id], self::$backupJobs[$id], self::$backupResults[$id], self::$pendingWhitelistSettings[$id], self::$invalidBackupTimeWarned[$id]);
        $updating = self::updateStateFile($id, false);
        $creating = self::creationStateFile($id, false);
        foreach([$updating, $creating] as $stateFile){
            if($stateFile === ""){
                continue;
            }
            $base = substr($stateFile, 0, -strlen(".json"));
            foreach([$stateFile, $base . ".log", $base . "-installer.log"] as $file){
                if(is_file($file)){
                    @unlink($file);
                }
            }
        }
        return true;
    }
    /**
     * Ids of deleted servers, which aren't given to new servers until they are freed: id => ['name', 'type', 'version', 'node' ("" for
     * this PC), 'deletedAt']. Servers deleted before mcservers 1.39.0 are added from the deleted folder the first time.
     */
    private static function retiredIds():array{
        $retired = settings::read('retiredIds');
        if(!is_array($retired)){
            $retired = [];
            $serversDir = self::serverDir();
            foreach(is_string($serversDir) ? (glob(self::joinPath($serversDir, "deleted") . DIRECTORY_SEPARATOR . "[0-9][0-9][0-9]-*", GLOB_ONLYDIR) ?: []) : [] as $folder){
                $id = substr(basename($folder), 0, 3);
                if(!self::validateId($id, false) && !isset($retired[$id]) && !isset(self::nodeServerMap()[$id])){
                    $info = json_decode((string) @file_get_contents(self::joinPath($folder, "mcserversInfo.json")), true);
                    $retired[$id] = ['name' => (string) ($info['name'] ?? ""), 'type' => (string) ($info['version']['type'] ?? ""), 'version' => (string) ($info['version']['version'] ?? ""), 'node' => "", 'deletedAt' => (int) @filemtime($folder)];
                }
            }
            settings::set('retiredIds', $retired, true);
        }
        return $retired;
    }
    private static function retireId(string $id, array $info, string $nodeName):void{
        $retired = self::retiredIds();
        $retired[$id] = [
            'name' => (string) ($info['name'] ?? ""),
            'type' => (string) ($info['type'] ?? ""),
            'version' => (string) ($info['version'] ?? ""),
            'node' => $nodeName,
            'deletedAt' => time()
        ];
        ksort($retired);
        if(!settings::set('retiredIds', $retired, true)){
            mklog(2, "Failed to save that server " . $id . "'s id is retired");
        }
    }
    /**
     * The ids of deleted servers that aren't given to new servers yet, with how many backups each still has.
     *
     * @return array A list of ['id', 'name', 'type', 'version', 'node', 'deletedAt', 'backups' (count, or null if its PC can't be reached), 'backupBytes', 'error'].
     */
    public static function listRetiredServers():array{
        $list = [];
        foreach(self::retiredIds() as $id => $info){
            $id = (string) $id;
            $backups = self::retiredBackupsOn($id, (string) $info['node']);
            $list[] = $info + ['id' => $id, 'backups' => $backups['count'] ?? null, 'backupBytes' => $backups['bytes'] ?? null, 'error' => $backups === null ? "Its PC can't be reached" : ""];
        }
        return $list;
    }
    /**
     * Deletes every backup of a deleted server, so its id can be freed.
     *
     * @return array ['success' => bool, 'error', 'deleted' => how many].
     */
    public static function deleteRetiredBackups(string $id):array{
        $info = self::retiredIds()[$id] ?? null;
        if($info === null){
            return ['success' => false, 'error' => "Server " . $id . " isn't a deleted server", 'deleted' => 0];
        }
        if($info['node'] === ""){
            return self::deleteAllBackups($id);
        }
        $result = self::nodeForward((string) $info['node'], "deleteAllBackups", [$id]);
        return $result['success'] && is_array($result['result']) ? $result['result'] : ['success' => false, 'error' => $result['error'] !== "" ? $result['error'] : "Its PC can't be reached", 'deleted' => 0];
    }
    /**
     * Lets a deleted server's id be given to a new server again. Refused while it still has backups, as a new server would take them as its own.
     *
     * @return array ['success' => bool, 'error'].
     */
    public static function freeRetiredId(string $id):array{
        $info = self::retiredIds()[$id] ?? null;
        if($info === null){
            return ['success' => false, 'error' => "Server " . $id . " isn't a deleted server"];
        }
        $backups = self::retiredBackupsOn($id, (string) $info['node']);
        if($backups === null){
            return ['success' => false, 'error' => "The PC server " . $id . " was on can't be reached to check it has no backups left"];
        }
        if($backups['count'] > 0){
            return ['success' => false, 'error' => "Server " . $id . " still has " . $backups['count'] . ($backups['count'] === 1 ? " backup, delete it first" : " backups, delete them first")];
        }
        // Its backupState.json and old backup times go too, so a new server with the id doesn't get them.
        if($info['node'] === ""){
            self::deleteAllBackups($id);
            self::forgetServerMemory($id);
        }
        else{
            self::nodeForward((string) $info['node'], "deleteAllBackups", [$id]);
            self::nodeForward((string) $info['node'], "forgetServerMemory", [$id]);
        }
        $retired = self::retiredIds();
        unset($retired[$id]);
        if(!settings::set('retiredIds', $retired, true)){
            return ['success' => false, 'error' => "The list of deleted servers couldn't be saved"];
        }
        return ['success' => true, 'error' => ""];
    }
    /**
     * How many backups a deleted server has on its PC, null if that PC can't be reached.
     */
    private static function retiredBackupsOn(string $id, string $nodeName):?array{
        if($nodeName === ""){
            return self::retiredBackupInfo($id);
        }
        $result = self::nodeForward($nodeName, "retiredBackupInfo", [$id]);
        return $result['success'] && is_array($result['result']) ? $result['result'] : null;
    }
    /**
     * How many backups a server that isn't on this PC has in this PC's backups folder.
     * @internal
     *
     * @return array ['count', 'bytes'].
     */
    public static function retiredBackupInfo(string $id):array{
        $folder = self::backupsFolder($id);
        $count = 0;
        $bytes = 0;
        foreach($folder !== null && is_dir($folder) ? self::backupArchives($folder) : [] as $file){
            $count++;
            $bytes += (int) @filesize($file);
        }
        return ['count' => $count, 'bytes' => $bytes];
    }
    /**
     * Deletes every backup in this PC's backups folder of a server that isn't on this PC, and its backupState.json.
     * @internal Use deleteRetiredBackups().
     */
    public static function deleteAllBackups(string $id):array{
        if(preg_match('/^\d{3}$/', $id) !== 1 || self::validateId($id, false)){
            return ['success' => false, 'error' => "Server " . $id . " is on this PC, its backups can be deleted on its Backups page", 'deleted' => 0];
        }
        $folder = self::backupsFolder($id);
        if($folder === null){
            return ['success' => true, 'error' => "", 'deleted' => 0];
        }
        if(!is_dir($folder)){
            self::forgetLegacyBackupState($id, dirname($folder));
            return ['success' => true, 'error' => "", 'deleted' => 0];
        }
        $deleted = 0;
        $failed = [];
        foreach(self::backupArchives($folder) as $file){
            if(@unlink($file)){
                $deleted++;
            }
            else{
                $failed[] = basename($file);
            }
        }
        if($failed !== []){
            return ['success' => false, 'error' => "Couldn't delete " . implode(", ", $failed), 'deleted' => $deleted];
        }
        $statePath = self::joinPath($folder, "backupState.json");
        if(is_file($statePath)){
            @unlink($statePath);
        }
        unset(self::$backupStateCache[$statePath]);
        self::forgetLegacyBackupState($id, dirname($folder));
        @rmdir($folder);
        mklog(1, "Deleted the " . $deleted . " backups of deleted server " . $id);
        return ['success' => true, 'error' => "", 'deleted' => $deleted];
    }
    //All servers
    /**
     * Gets a list of all the states of the minecraft servers.
     *
     * @param boolean $checkSettings Weather to include the servers name and version info in the response.
     * @return array|false State information for every server on success or false on failure.
     */
    public static function getManagerServerStates(bool $checkSettings=false):array|false{
        return communicator_client::customAction("mcservers", "getManagerStates", [$checkSettings]);
    }
    /**
     * Lists all servers.
     *
     * @return array|false A list of all the server ids or false on failure.
     */
    public static function allServers():array|false{
        $servers = [];
        $serversDir = self::serverDir();
        if(!is_string($serversDir)){
            return false;
        }

        $files = glob($serversDir . '/[0-9][0-9][0-9]/mcserversInfo.json');
        if(!is_array($files)){
            return false;
        }

        foreach($files as $path){
            $maybeId = basename(dirname($path));
            if(self::validateId($maybeId, true)){
                $servers[] = $maybeId;
            }
        }

        return $servers;
    }
    /**
     * Gets a servers directory, if the id is empty it gets the directory that holds all the servers.
     *
     * @param string $id The optional server id.
     * @return string|false The directory on success or false on failure.
     */
    public static function serverDir(string $id=""):string|false{
        $path = self::settingPath('serversPath');
        if(!is_string($path)){
            return false;
        }

        if(!self::ensureDir($path)){
            return false;
        }

        $path = realpath($path);
        if($path === false){
            return false;
        }

        if(!empty($id)){
            if(!self::validateId($id, true)){
                return false;
            }
            $path = self::joinPath($path, $id);
        }

        return $path;
    }
    /**
     * Joins path parts with the separator for this OS, also converting separators inside the parts,
     * so "%worldname%/datapacks" and "logs\latest.log" from config files work on both Windows and Linux.
     */
    private static function joinPath(string ...$parts):string{
        $path = implode(DIRECTORY_SEPARATOR, array_filter($parts, fn($part) => $part !== ""));
        $path = str_replace(['\\', '/'], DIRECTORY_SEPARATOR, $path);
        // A part ending in a separator, such as a drive's root (M:\), would otherwise double it. A network path's leading \\ stays.
        return DIRECTORY_SEPARATOR === "\\" ? preg_replace('#(?<!^)[\\\\/]{2,}#', "\\\\", $path) : preg_replace('#/{2,}#', "/", $path);
    }
    /**
     * Makes sure a folder exists, making its parents one at a time. PHP's own recursive mkdir can try to make the root of a mapped network drive
     * or share (M:\ or \\server\share), which fails with "File exists" or "Invalid argument" warnings, as PHP can't tell such a root exists.
     */
    private static function ensureDir(string $dir):bool{
        $dir = self::joinPath($dir);
        // A relative path (the defaults, such as "mcservers") is from PHP-CLI's folder. Made whole first, or its first part's parent
        // would be "." and taken for a drive that isn't there.
        $absolute = DIRECTORY_SEPARATOR === "\\" ? preg_match('#^(?:[A-Za-z]:\\\\|\\\\\\\\)#', $dir) === 1 : str_starts_with($dir, "/");
        if(!$absolute){
            $cwd = getcwd();
            if($cwd === false){
                self::$lastFileError = "the current folder couldn't be found, for " . $dir;
                return false;
            }
            $dir = self::joinPath($cwd, $dir);
        }
        // PHP on Windows can't stat the root of a network share (\\server\share, or a drive mapped to one such as M:\), so is_dir() says
        // it isn't there, and may say so for folders in it too. It can be opened though.
        if(is_dir($dir) || self::canOpenDir($dir)){
            return true;
        }
        $parent = dirname($dir);
        if($parent === $dir || $parent === "." || $parent === ""){
            self::$lastFileError = "the drive or share " . $dir . " isn't there";
            return false;
        }
        if(file_exists($dir)){
            self::$lastFileError = $dir . " is a file, not a folder";
            return false;
        }
        if(!self::ensureDir($parent)){
            return false;
        }
        mklog(0, "Creating directory " . $dir);
        error_clear_last();
        $made = @mkdir($dir);
        $mkdirError = error_get_last()['message'] ?? "unknown error";
        if($made || is_dir($dir) || self::canOpenDir($dir)){
            return true;
        }
        self::$lastFileError = "the folder " . $dir . " couldn't be made (" . $mkdirError . ")";
        return false;
    }
    private static function canOpenDir(string $dir):bool{
        $handle = @opendir($dir);
        if($handle === false){
            return false;
        }
        closedir($handle);
        return true;
    }
    /**
     * Reads a path setting, a setting saved on Windows with backslashes still works on Linux.
     */
    private static function settingPath(string $settingName):string|false{
        $path = settings::read($settingName);
        if(!is_string($path) || $path === ""){
            return false;
        }
        return self::joinPath($path);
    }
    private static function nullDevice():string{
        return PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    }
    /**
     * Reads a server.properties file, every value is the text in the file, e.g. "true", not converted like parse_ini_file does
     * (parse_ini_file turns true into "1" and false into "", which Minecraft reads back as false).
     *
     * @return array|false The properties, or false if the file could not be read.
     */
    private static function readPropertiesFile(string $file):array|false{
        $lines = @file($file, FILE_IGNORE_NEW_LINES);
        if(!is_array($lines)){
            return false;
        }

        $properties = [];
        foreach($lines as $line){
            $line = ltrim(rtrim($line, "\r"));
            if($line === "" || $line[0] === "#" || $line[0] === "!"){
                continue;
            }

            $equals = strpos($line, "=");
            if($equals === false){
                continue;
            }

            $properties[rtrim(substr($line, 0, $equals))] = ltrim(substr($line, $equals + 1));
        }

        return $properties;
    }
    //Server process
    /**
     * Gets the pid of the java process at the bottom of a process tree.
     *
     * @param string|integer $pid The pid of the parent process.
     * @return string The pid of the bottom java process, or "unknown" on failure.
     */
    public static function getRootJavaProcess(string|int $pid):string{
        $pid = (int) $pid;

        // On Windows proc_open starts cmd.exe, which starts java.exe. On Linux the run command uses exec, so it is Java itself.
        foreach(sysenv::childProcesses($pid) as $childPid => $name){
            if(self::isJavaProcessName($name)){
                $deeper = self::getRootJavaProcess($childPid);
                return $deeper !== "unknown" ? $deeper : (string) $childPid;
            }
        }

        if(self::isJavaProcessName(sysenv::processName($pid) ?? "")){
            return (string) $pid;
        }

        return "unknown";
    }
    private static function isJavaProcessName(string $name):bool{
        return in_array(strtolower($name), ["java", "java.exe", "javaw.exe"], true);
    }
    /**
     * Gets the generated start command used to start the minecraft server.
     *
     * @param string $id The id of the server.
     * @return string|false The command string on success or false on failure.
     */
    public static function whatIsTheStartCommand(string $id):string|false{
        $serverDir = self::serverDir($id);
        if(!is_string($serverDir)){
            return false;
        }

        $serverInfo = self::serverInfo($id);
        if(!is_array($serverInfo)){
            return false;
        }

        return self::manager_makeRunCommand($serverInfo, $serverDir) ?? false;
    }
    //Content
    /**
     * Adds some modrinth content to a server.
     *
     * @param string $id The id of the server.
     * @param string $projectId The project id of the modrinth content.
     * @param string $versionId The version id of the modrinth content.
     * @param string $type The type of modrinth content, this is used for the destination of the content, this can be mod, plugin, datapack or resoursepack.
     * @return string A text response that starts with "Success" on success.
     */
    public static function addModrinthContentToServer(string $id, string $projectId, string $versionId, string $type):string{
        if(!self::validateId($id, false)){
            return "Failed.\nInvalid server id.";
        }
        $info = self::serverInfo($id);
        if(!is_array($info)){
            return "Failed.\nUnable to read server info.";
        }

        if($type === "modpack"){
            return "Failed.\nModpacks cannot be added to an existing server.";
        }
        if(!in_array($type, ["mod","plugin","resourcepack","datapack"])){
            return "Failed.\nIncorrect content type.";
        }

        if(($info['abilities'][$type . 's'] ?? false) !== true){
            return "Failed.\nServer does not allow " . $type . "s.";
        }

        // The loader used to pick dependency versions, the same ones the website lists versions with.
        $loader = match($type){
            "resourcepack" => "minecraft",
            "datapack" => "datapack",
            default => $info['version']['type']
        };

        $results = modrinth_api::downloadFile($projectId, $versionId, self::contentGameVersion($info), $loader);

        if(!is_array($results) || empty($results)){
            return "Failed.\nNo results returned or dependency incompatible with server.";
        }
        $results = self::fitContentTypes($results, $info, $type);

        //Pre go through and check if types are compatible
        foreach($results as $result){
            if(($info['abilities'][$result['type'] . 's'] ?? false) !== true){
                return "Failed.\nDependency error.\n Server does not allow " . $result['type'] . "s.";
            }
        }

        $files = [];
        foreach($results as $result){
            $fileName = files::getFileName($result["file"]);
            $files[$fileName] = $result['type'];

            $destination = self::getTypeDestination($id,$result['type'],$result["file"]);

            if($destination === "server.properties"){
                $serverProperties = self::parseServerPropertiesFile($id);
                if(!is_array($serverProperties)){
                    return "Failed.\nFailed to read existing server.properties";
                }

                $serverProperties['resource-pack'] = $result['url'];
                $serverProperties['resource-pack-sha1'] = sha1_file($result["file"]);
                if(!self::writeServerPropertiesFile($id, $serverProperties)){
                    return "Failed.\nFailed to save existing server.properties";
                }

                $serverDir = self::serverDir($id);
                if(!is_string($serverDir)){
                    return "Partially succeded.\nFailed to get server directory while saving resourcepack attributions";
                }

                if(!json::writeFile(self::joinPath($serverDir, "server.properties.resourcepack.json"), ["custom"=>false,"projectId"=>$result["projectId"],"versionId"=>$result["versionId"]], true)){
                    return "Partially succeded.\nFailed to save resourcepack attributions";
                }
            }
            elseif(is_string($destination)){
                // Already there when the same version is added again.
                if(is_file($destination) || files::copyFile($result["file"], $destination)){
                    if(!json::writeFile($destination . ".json", ["custom"=>false,"projectId"=>$result["projectId"],"versionId"=>$result["versionId"]], true)){
                        return "Failed halfway.\nUnable to save attributions for file:\n" . $fileName;
                    }
                }
                else{
                    return "Failed halfway.\nUnable to copy file:\n" . $fileName;
                }
            }
            else{
                return "Failed to get file destination.";
            }
        }

        $returnString = "Success!\nAll files successfully downloaded.\n";
        foreach($files as $file => $fileType){
            $returnString .= ucfirst($fileType) . ": " . $file . "\n";
        }

        return $returnString;
    }
    /**
     * Checks which of a server's mods, plugins or datapacks have newer versions on Modrinth for the server's loader and Minecraft version.
     * Files added by hand that are on Modrinth are recognised by their hash, and linked to their Modrinth project from then on (the json
     * file next to them). Files linked to a project with linkContent() are checked too, but which version they are can't always be told.
     * A newer version is one of the same kind or more stable: a release is only updated to a release, a beta to a release or beta.
     * A newer version that is less stable than that is given as 'newer', for projects that have moved on to betas or alphas.
     *
     * @param string $id The server's id.
     * @param string $type mod, plugin or datapack.
     * @return array ['success' => bool, 'error', 'files' => file name => ['projectId' (or null if it isn't linked to Modrinth), 'title',
     * 'linkedBy' (add: added from Modrinth, file: recognised by its hash, search: linked by hand, or null), 'installed' (['id', 'number',
     * 'type'], or null if not known), 'latest' (['id', 'number', 'type', 'date', 'file'], or null if there is none for this server),
     * 'update' (whether latest is newer than what is installed), 'newer' (['id', 'number', 'type', 'date', 'file'] of a newer version that is less
     * stable than the installed one, and newer than latest, or null)]].
     */
    public static function contentUpdates(string $id, string $type):array{
        $fail = fn(string $error) => ['success' => false, 'error' => $error, 'files' => []];
        if(!self::validateId($id, false)){
            return $fail("Server " . $id . " doesn't exist");
        }
        if(!in_array($type, ["mod", "plugin", "datapack"], true)){
            return $fail("Only mods, plugins and datapacks can be updated");
        }
        $info = self::serverInfo($id);
        $files = self::contentFiles($id, $type);
        if(!is_array($info) || $files === null){
            return $fail("The server's " . $type . "s couldn't be listed");
        }
        $loaders = self::contentLoaders($info, $type);
        $gameVersion = self::contentGameVersion($info);

        $hashes = [];
        foreach($files as $name => $path){
            $hash = self::cachedSha1($path);
            if($hash !== null){
                $hashes[$name] = $hash;
            }
        }
        $byHash = modrinth_api::versionsFromHashes(array_values($hashes));
        if(!is_array($byHash)){
            return $fail("Modrinth couldn't be reached");
        }

        $entries = [];
        $searchLinked = [];
        foreach($files as $name => $path){
            $side = is_file($path . ".json") ? json_decode((string) @file_get_contents($path . ".json"), true) : null;
            $side = is_array($side) ? $side : null;
            $version = isset($hashes[$name]) && is_array($byHash[$hashes[$name]] ?? null) ? $byHash[$hashes[$name]] : null;
            $entry = ['projectId' => null, 'title' => null, 'linkedBy' => null, 'installed' => null, 'latest' => null, 'update' => false, 'newer' => null];

            if($version !== null && is_string($version['project_id'] ?? null)){
                // The file itself is on Modrinth, which says exactly what it is.
                $linkedBy = $side !== null && ($side['projectId'] ?? null) === $version['project_id'] ? (string) ($side['linkedBy'] ?? "add") : "file";
                $entry['projectId'] = $version['project_id'];
                $entry['linkedBy'] = $linkedBy;
                $entry['installed'] = self::versionSummary($version);
                if($side === null || ($side['projectId'] ?? null) !== $version['project_id'] || ($side['versionId'] ?? null) !== ($version['id'] ?? null)){
                    self::writeContentLink($path, (string) $version['project_id'], is_string($version['id'] ?? null) ? $version['id'] : null, $linkedBy);
                }
            }
            elseif($side !== null && is_string($side['projectId'] ?? null) && ($side['custom'] ?? false) !== true){
                $entry['projectId'] = $side['projectId'];
                $entry['linkedBy'] = (string) ($side['linkedBy'] ?? "add");
                if(is_string($side['versionId'] ?? null)){
                    $entry['installed'] = ['id' => $side['versionId'], 'number' => null, 'type' => null, 'date' => null];
                }
                $searchLinked[$name] = $side['projectId'];
            }
            $entries[$name] = $entry;
        }

        // The newest versions of files Modrinth recognised, asked for in groups by how stable the installed version is.
        $groups = ['release' => [], 'beta' => [], 'alpha' => []];
        $nameOfHash = [];
        foreach($entries as $name => $entry){
            if($entry['installed'] !== null && isset($hashes[$name]) && !isset($searchLinked[$name])){
                $groups[$entry['installed']['type'] ?? "release"][] = $hashes[$name];
                $nameOfHash[$hashes[$name]] = $name;
            }
        }
        $allowed = ['release' => ["release"], 'beta' => ["release", "beta"], 'alpha' => ["release", "beta", "alpha"]];
        $latestByHash = [];
        $newestByHash = [];
        foreach($groups as $kind => $groupHashes){
            if($groupHashes === []){
                continue;
            }
            $latest = modrinth_api::latestVersionsFromHashes($groupHashes, $loaders, $gameVersion === false ? [] : [$gameVersion], $allowed[$kind] ?? ["release"]);
            if(is_array($latest)){
                $latestByHash += $latest;
                continue;
            }
            // Modrinth wouldn't say by the files' hashes, so each project's versions are looked through instead.
            foreach($groupHashes as $hash){
                $versions = modrinth_api::listProjectVersions((string) $entries[$nameOfHash[$hash]]['projectId'], $gameVersion, false, false);
                if(!is_array($versions)){
                    return $fail("Modrinth couldn't be reached");
                }
                $best = self::bestContentVersion($versions, $loaders, $allowed[$kind] ?? ["release"]);
                if($best !== null){
                    $latestByHash[$hash] = $best;
                }
                if($kind !== "alpha"){
                    $newest = self::bestContentVersion($versions, $loaders, ["release", "beta", "alpha"], true);
                    if($newest !== null){
                        $newestByHash[$hash] = $newest;
                    }
                }
            }
        }
        // The newest version of any kind, for files whose installed version is a release or beta, so a project that only puts out betas or
        // alphas now (Simple Voice Chat's Velocity plugin is all alphas after a beta) shows that there is something newer.
        $stableHashes = array_values(array_diff(array_merge($groups['release'], $groups['beta']), array_keys($newestByHash)));
        if($stableHashes !== []){
            $newest = modrinth_api::latestVersionsFromHashes($stableHashes, $loaders, $gameVersion === false ? [] : [$gameVersion], ["release", "beta", "alpha"]);
            foreach($stableHashes as $hash){
                if(is_array($newest)){
                    if(is_array($newest[$hash] ?? null)){
                        $newestByHash[$hash] = $newest[$hash];
                    }
                    continue;
                }
                $versions = modrinth_api::listProjectVersions((string) $entries[$nameOfHash[$hash]]['projectId'], $gameVersion, false, false);
                $best = is_array($versions) ? self::bestContentVersion($versions, $loaders, ["release", "beta", "alpha"], true) : null;
                if($best !== null){
                    $newestByHash[$hash] = $best;
                }
            }
        }
        // Files linked to a project without Modrinth knowing the file: the newest release for this server, or newest beta or alpha if there is none.
        foreach($searchLinked as $name => $projectId){
            $versions = modrinth_api::listProjectVersions($projectId, $gameVersion, false, false);
            foreach(is_array($versions) ? $versions : [] as $candidate){
                // The installed version, when it is known, for its number and date.
                if(is_array($candidate) && $entries[$name]['installed'] !== null && ($candidate['id'] ?? null) === $entries[$name]['installed']['id']){
                    $entries[$name]['installed'] = self::versionSummary($candidate);
                }
            }
            $best = self::bestContentVersion(is_array($versions) ? $versions : [], $loaders, ["release", "beta", "alpha"]);
            if($best !== null){
                $latestByHash["linked:" . $name] = $best;
                $newestByHash["linked:" . $name] = self::bestContentVersion($versions, $loaders, ["release", "beta", "alpha"], true);
            }
        }

        $titles = modrinth_api::getProjects(array_values(array_filter(array_column($entries, 'projectId'))));
        foreach($entries as $name => &$entry){
            if($entry['projectId'] === null){
                continue;
            }
            $entry['title'] = is_array($titles) ? ($titles[$entry['projectId']]['title'] ?? null) : null;
            $key = isset($searchLinked[$name]) ? "linked:" . $name : ($hashes[$name] ?? "");
            $latest = $latestByHash[$key] ?? null;
            $installed = $entry['installed'];
            if(is_array($latest)){
                $entry['latest'] = self::versionSummary($latest);
                $entry['update'] = $installed === null
                    || ($installed['id'] !== $entry['latest']['id'] && ($installed['date'] === null || strcmp((string) $entry['latest']['date'], (string) $installed['date']) > 0));
            }
            $newest = $newestByHash[$key] ?? null;
            if(is_array($newest)){
                $newest = self::versionSummary($newest);
                // Newer than both what is installed and what an update would install.
                $after = max((string) ($installed['date'] ?? ""), (string) ($entry['latest']['date'] ?? ""));
                if($newest['id'] !== ($installed['id'] ?? null) && $newest['id'] !== ($entry['latest']['id'] ?? null) && strcmp((string) $newest['date'], $after) > 0){
                    $entry['newer'] = $newest;
                }
            }
        }
        unset($entry);

        return ['success' => true, 'error' => "", 'files' => $entries];
    }
    /**
     * Updates some of a server's mods, plugins or datapacks to the newest versions contentUpdates() finds. The new version's file
     * replaces the old one, and anything it now needs that isn't there is added too. The server has to be stopped, as a running
     * server's files can't be replaced on Windows.
     *
     * @param array $fileNames The files to update.
     * @param bool $newer Update to the newer, less stable, version contentUpdates() gives as 'newer' instead (e.g. an alpha in place of a beta).
     * From then on the file is updated to versions as unstable as that one.
     * @return array ['success' => bool (all of them were updated), 'error', 'results' => file name => ['success', 'error', 'file' (the new file), 'added' (files it needed that were added)]].
     */
    public static function updateContent(string $id, string $type, array $fileNames, bool $newer=false):array{
        $fail = fn(string $error) => ['success' => false, 'error' => $error, 'results' => []];
        $state = self::contentServerState($id);
        if($state !== "stopped"){
            return $fail("Stop the server to update its " . $type . "s");
        }
        $check = self::contentUpdates($id, $type);
        if(!$check['success']){
            return $fail($check['error']);
        }
        $info = self::serverInfo($id);
        $files = self::contentFiles($id, $type) ?? [];
        $loaders = self::contentLoaders($info, $type);

        $results = [];
        foreach($fileNames as $fileName){
            $fileName = (string) $fileName;
            $entry = $check['files'][$fileName] ?? null;
            if(!is_array($entry) || !isset($files[$fileName])){
                $results[$fileName] = ['success' => false, 'error' => "It isn't there", 'file' => null, 'added' => []];
                continue;
            }
            $target = $newer ? ($entry['newer'] ?? null) : ($entry['update'] ? $entry['latest'] : null);
            if(!is_array($target)){
                $results[$fileName] = ['success' => false, 'error' => "There is no newer version", 'file' => null, 'added' => []];
                continue;
            }
            $results[$fileName] = self::replaceContent($id, $type, $files[$fileName], (string) $entry['projectId'], (string) $target['id'], self::contentGameVersion($info), $loaders[0]);
        }
        $failed = array_filter($results, fn($result) => !$result['success']);
        return ['success' => $failed === [], 'error' => $failed === [] ? "" : count($failed) . " couldn't be updated", 'results' => $results];
    }
    /**
     * Links a file added by hand to its Modrinth project, so it can be updated. Which version it is is found from its file name if
     * the project has a file with that name.
     *
     * @return array ['success' => bool, 'error', 'versionId' => the version it is, or null if that couldn't be told].
     */
    public static function linkContent(string $id, string $type, string $fileName, string $projectId):array{
        $fail = fn(string $error) => ['success' => false, 'error' => $error, 'versionId' => null];
        $files = self::validateId($id, false) && in_array($type, ["mod", "plugin", "datapack"], true) ? self::contentFiles($id, $type) : null;
        if($files === null || !isset($files[$fileName])){
            return $fail($fileName . " isn't one of the server's " . $type . "s");
        }
        if(preg_match('/^[A-Za-z0-9]+$/', $projectId) !== 1){
            return $fail("Invalid project id");
        }
        $versions = modrinth_api::listProjectVersions($projectId, false, false, false);
        if(!is_array($versions)){
            return $fail("That project couldn't be found on Modrinth");
        }
        $versionId = null;
        foreach($versions as $version){
            foreach(is_array($version['files'] ?? null) ? $version['files'] : [] as $file){
                if(is_array($file) && ($file['filename'] ?? null) === $fileName && is_string($version['id'] ?? null)){
                    $versionId = $version['id'];
                    break 2;
                }
            }
        }
        if(!self::writeContentLink($files[$fileName], $projectId, $versionId, "search")){
            return $fail("The link couldn't be saved next to the file");
        }
        return ['success' => true, 'error' => "", 'versionId' => $versionId];
    }
    /**
     * Forgets which Modrinth project a file is from (deletes the json file next to it).
     */
    public static function unlinkContent(string $id, string $type, string $fileName):array{
        $files = self::validateId($id, false) && in_array($type, ["mod", "plugin", "datapack"], true) ? self::contentFiles($id, $type) : null;
        if($files === null || !isset($files[$fileName])){
            return ['success' => false, 'error' => $fileName . " isn't one of the server's " . $type . "s"];
        }
        $side = $files[$fileName] . ".json";
        if(is_file($side) && !@unlink($side)){
            return ['success' => false, 'error' => "The link next to the file couldn't be deleted"];
        }
        return ['success' => true, 'error' => ""];
    }
    /**
     * Deletes one of a server's mods, plugins or datapacks, and the json file next to it. Datapacks that are folders are deleted with
     * everything in them. The server has to be stopped, as a running server's files can't be deleted on Windows.
     *
     * @return array ['success' => bool, 'error'].
     */
    public static function deleteContent(string $id, string $type, string $fileName):array{
        $fail = fn(string $error) => ['success' => false, 'error' => $error];
        if(!self::validateId($id, false)){
            return $fail("Server " . $id . " doesn't exist");
        }
        if(!in_array($type, ["mod", "plugin", "datapack"], true)){
            return $fail("Only mods, plugins and datapacks can be deleted here");
        }
        $destination = self::getTypeDestination($id, $type, "*");
        if(!is_string($destination) || $destination === "server.properties"){
            return $fail("The server's " . $type . "s couldn't be found");
        }
        // Only a name listContents() lists: no folders apart from datapacks, and nothing outside the folder.
        $path = null;
        foreach(glob($destination) ?: [] as $candidate){
            if(basename($candidate) === $fileName && !is_link($candidate)
                && (is_file($candidate) || ($type === "datapack" && is_dir($candidate) && is_file(self::joinPath($candidate, "pack.mcmeta"))))){
                $path = $candidate;
                break;
            }
        }
        if($path === null || str_ends_with($fileName, ".json") && file_exists(substr($path, 0, -5))){
            return $fail($fileName . " isn't one of the server's " . $type . "s");
        }
        if(self::contentServerState($id) !== "stopped"){
            return $fail("Stop the server to delete its " . $type . "s");
        }
        if(self::updateLockInfo($id) !== null){
            return $fail("The server is being updated");
        }
        $gone = is_dir($path) ? self::deleteSome($path, 60) === true : @unlink($path);
        if(!$gone){
            return $fail($fileName . " couldn't be deleted" . (is_dir($path) ? ", some of it may be gone" : ", it may be open in another program"));
        }
        if(is_file($path . ".json")){
            @unlink($path . ".json");
        }
        mklog(1, "Deleted the " . $type . " " . $fileName . " of server " . $id);
        return ['success' => true, 'error' => ""];
    }
    /**
     * Puts a Modrinth version in place of a file, see updateContent().
     */
    private static function replaceContent(string $id, string $type, string $oldPath, string $projectId, string $versionId, string|false $gameVersion, string $loader):array{
        $result = ['success' => false, 'error' => "", 'file' => null, 'added' => []];
        $downloads = modrinth_api::downloadFile($projectId, $versionId, $gameVersion, $loader);
        if(!is_array($downloads) || $downloads === []){
            $result['error'] = "The new version, or something it needs, couldn't be downloaded";
            return $result;
        }
        $info = self::serverInfo($id);
        $downloads = self::fitContentTypes($downloads, $info, $type);
        foreach($downloads as $download){
            if(($info['abilities'][$download['type'] . 's'] ?? false) !== true){
                $result['error'] = "The new version needs a " . $download['type'] . ", which this server can't have";
                return $result;
            }
        }

        $main = array_shift($downloads);
        $destination = self::getTypeDestination($id, $type, $main['file']);
        if(!is_string($destination) || $destination === "server.properties"){
            $result['error'] = "Where it goes couldn't be worked out";
            return $result;
        }
        // Copied next to it first, so a failed copy leaves the old file as it was.
        $temporary = $destination . ".download";
        if(!files::copyFile($main['file'], $temporary) || !@rename($temporary, $destination)){
            @unlink($temporary);
            $result['error'] = "The new file couldn't be put in place";
            return $result;
        }
        self::writeContentLink($destination, $projectId, $versionId, "add");
        $result['file'] = basename($destination);
        if(realpath($destination) !== realpath($oldPath)){
            if(!@unlink($oldPath)){
                $result['error'] = "The new version is there, but the old file " . basename($oldPath) . " couldn't be deleted, delete it before starting the server";
                return $result;
            }
            @unlink($oldPath . ".json");
        }

        // What the new version needs that isn't there already. A project that is there is left as it is, it can be updated itself.
        foreach($downloads as $download){
            $present = false;
            foreach(self::contentFiles($id, $download['type']) ?? [] as $path){
                $side = json_decode((string) @file_get_contents($path . ".json"), true);
                if(is_array($side) && ($side['projectId'] ?? null) === $download['projectId']){
                    $present = true;
                    break;
                }
            }
            if($present){
                continue;
            }
            $depDestination = self::getTypeDestination($id, $download['type'], $download['file']);
            if(is_string($depDestination) && $depDestination !== "server.properties" && (is_file($depDestination) || files::copyFile($download['file'], $depDestination))){
                self::writeContentLink($depDestination, $download['projectId'], $download['versionId'], "add");
                $result['added'][] = basename($depDestination);
            }
            else{
                $result['error'] = "It needs " . basename($download['file']) . ", which couldn't be added";
                return $result;
            }
        }
        $result['success'] = true;
        return $result;
    }
    /**
     * The version to update to from a project's versions: the newest release for the loaders, or the newest beta or alpha if there is
     * none (of the types allowed). With $newest, just the newest of the types allowed.
     */
    private static function bestContentVersion(array $versions, array $loaders, array $types, bool $newest=false):?array{
        $best = null;
        $bestRank = 0;
        foreach($versions as $candidate){
            if(!is_array($candidate) || array_intersect($loaders, (array) ($candidate['loaders'] ?? [])) === [] || !in_array($candidate['version_type'] ?? "release", $types, true)){
                continue;
            }
            $rank = $newest ? 1 : (['release' => 3, 'beta' => 2, 'alpha' => 1][$candidate['version_type'] ?? "release"] ?? 1);
            if($best === null || $rank > $bestRank || ($rank === $bestRank && strcmp((string) ($candidate['date_published'] ?? ""), (string) ($best['date_published'] ?? "")) > 0)){
                $best = $candidate;
                $bestRank = $rank;
            }
        }
        return $best;
    }
    /**
     * The files of a type of content, without the json files next to them: file name => path. Null if they can't be listed.
     */
    private static function contentFiles(string $id, string $type):?array{
        $destination = self::getTypeDestination($id, $type, "*");
        if(!is_string($destination) || $destination === "server.properties"){
            return null;
        }
        $files = [];
        foreach(glob($destination) ?: [] as $path){
            if(!is_file($path) || (str_ends_with($path, ".json") && file_exists(substr($path, 0, -5))) || str_ends_with($path, ".download")){
                continue;
            }
            $files[basename($path)] = $path;
        }
        ksort($files, SORT_NATURAL | SORT_FLAG_CASE);
        return $files;
    }
    /**
     * Picks what each downloaded file is for this server, for versions that are more than one type (e.g. a mod and a Velocity plugin):
     * the type asked for for the first file, then the first of each file's types the server can have (modrinth_api 1.4.2's 'types').
     */
    private static function fitContentTypes(array $downloads, array $info, string $mainType):array{
        foreach($downloads as $index => $download){
            $types = is_array($download['types'] ?? null) ? $download['types'] : [$download['type']];
            if($index === array_key_first($downloads) && in_array($mainType, $types, true)){
                $downloads[$index]['type'] = $mainType;
                continue;
            }
            foreach($types as $candidate){
                if(($info['abilities'][$candidate . 's'] ?? false) === true){
                    $downloads[$index]['type'] = $candidate;
                    break;
                }
            }
        }
        return $downloads;
    }
    /**
     * The Minecraft version to look for a server's mods, plugins and datapacks on Modrinth with, or false for any. Proxies (Velocity,
     * Waterfall) have their own version, while their plugins on Modrinth list the Minecraft versions they let players join with, so
     * their plugins are found by loader alone.
     */
    public static function contentGameVersion(array $info):string|false{
        $type = (string) ($info['version']['type'] ?? "");
        return in_array($type, self::PROXY_TYPES, true) ? false : (string) ($info['version']['version'] ?? "");
    }
    /**
     * The Modrinth loaders content for a server can be made for.
     */
    private static function contentLoaders(array $info, string $type):array{
        if($type === "datapack"){
            return ["datapack"];
        }
        $serverType = (string) $info['version']['type'];
        return match($serverType){
            "paper" => ["paper", "spigot", "bukkit"],
            "purpur" => ["purpur", "paper", "spigot", "bukkit"],
            "waterfall" => ["waterfall", "bungeecord"],
            default => [$serverType]
        };
    }
    private static function versionSummary(array $version):array{
        $file = null;
        foreach(is_array($version['files'] ?? null) ? $version['files'] : [] as $candidate){
            if(is_array($candidate) && ($file === null || ($candidate['primary'] ?? false) === true)){
                $file = $candidate;
            }
        }
        return [
            'id' => is_string($version['id'] ?? null) ? $version['id'] : null,
            'number' => is_string($version['version_number'] ?? null) ? $version['version_number'] : null,
            'type' => in_array($version['version_type'] ?? null, ["release", "beta", "alpha"], true) ? $version['version_type'] : "release",
            'date' => is_string($version['date_published'] ?? null) ? $version['date_published'] : null,
            'file' => is_array($file) && is_string($file['filename'] ?? null) ? $file['filename'] : null
        ];
    }
    /**
     * Saves which Modrinth project and version a file is, in the json file next to it.
     *
     * @param string $linkedBy add (added from Modrinth), file (recognised by its hash) or search (linked by hand).
     */
    private static function writeContentLink(string $path, string $projectId, ?string $versionId, string $linkedBy):bool{
        return json::writeFile($path . ".json", ["custom" => false, "projectId" => $projectId, "versionId" => $versionId, "linkedBy" => $linkedBy], true);
    }
    /**
     * A file's SHA-1, remembered while it hasn't changed.
     */
    private static function cachedSha1(string $path):?string{
        static $cache = [];
        $stat = @stat($path);
        if(!is_array($stat)){
            return null;
        }
        $key = $stat['size'] . ":" . $stat['mtime'];
        if(($cache[$path]['key'] ?? null) !== $key){
            $hash = @sha1_file($path);
            if(!is_string($hash)){
                return null;
            }
            $cache[$path] = ['key' => $key, 'hash' => $hash];
        }
        return $cache[$path]['hash'];
    }
    /**
     * A server's state, from this process's server manager when this is it, or by asking it.
     */
    private static function contentServerState(string $id):string{
        foreach(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame){
            if(($frame['class'] ?? null) === "communicator_server"){
                return (string) (self::$serverStats[$id]['state'] ?? "stopped");
            }
        }
        return self::serverStatus($id);
    }
    /**
     * Lists the content installed in the server.
     *
     * @param string $id The id of the server.
     * @param string $type The type of content to list, this can be mod, plugin, datapack or resoursepack.
     * @return array|false An array of content on success or false on failure.
     */
    public static function listContents(string $id, string $type):array|false{
        if(!self::validateId($id,false)){
            return false;
        }
        
        $array = [];
        $destination = self::getTypeDestination($id, $type, "*");
        if(!is_string($destination)){
            return false;
        }

        if($destination === "server.properties"){
            $serverProperties = self::parseServerPropertiesFile($id);
            if(is_array($serverProperties) && isset($serverProperties['resource-pack'])){
                if(!empty($serverProperties['resource-pack'])){
                    $arrayFileNameKey = basename($serverProperties['resource-pack']);
                    $array[$arrayFileNameKey] = ["custom"=>true];
                }
            }

            $serverDir = self::serverDir($id);
            if(is_string($serverDir)){
                $resourcepackJson = self::joinPath($serverDir, "server.properties.resourcepack.json");
                if(is_file($resourcepackJson)){
                    if(isset($arrayFileNameKey)){
                        $array[$arrayFileNameKey] = json::readFile($resourcepackJson, false, []);
                    }
                    else{
                        $array['server.properties.' . $type] = json::readFile($resourcepackJson, false, []);
                    }
                }
            }
        }
        else{
            $contentFiles = glob($destination) ?: [];
            foreach($contentFiles as $contentFile){
                // Skip the attribution files saved next to content added from Modrinth, and folders (such as a plugin's config folder)
                // apart from datapacks that are folders.
                if(str_ends_with($contentFile, ".json") && file_exists(substr($contentFile, 0, -5))){
                    continue;
                }
                if(is_dir($contentFile) && !($type === "datapack" && is_file(self::joinPath($contentFile, "pack.mcmeta")))){
                    continue;
                }
                $arrayFileNameKey = basename($contentFile);
                $jsonFile = $contentFile . ".json";
                if(is_file($jsonFile)){
                    $array[$arrayFileNameKey] = json::readFile($jsonFile, false, []);
                }
                else{
                    $array[$arrayFileNameKey] = ["custom"=>true];
                }
            }
        }

        return $array;
    }
    /**
     * Gets the destination for some content.
     *
     * @param string $id The id of the server.
     * @param string $type The type of content, this can be mod, plugin, datapack or resoursepack.
     * @param string $file The path of the file that will go there, this is just used for the file name at the end of the path.
     * @return string|false The path where to put the file or false on failure.
     */
    public static function getTypeDestination(string $id, string $type, string $file):string|false{
        if(!self::validateId($id,false)){
            return false;
        }
        
        $fileName = basename($file);

        $info = self::serverInfo($id);
        if(!is_array($info)){
            return false;
        }

        $serverDir = self::serverDir($id);
        if(!is_string($serverDir)){
            return false;
        }

        $types = ["mod","plugin","resourcepack","datapack"];
        if(!in_array($type, $types)){
            return false;
        }

        if(!isset($info['abilities'][$type . 'sFolder']) || !is_string($info['abilities'][$type . 'sFolder'])){
            return false;
        }

        if(strtolower($info['abilities'][$type . 'sFolder']) === "url"){
            if($type !== "resourcepack"){
                return false;
            }
            if(!$info['spec']['hasPropertiesFile']){
                return false;
            }

            return "server.properties";
        }

        $destination = self::joinPath($serverDir, $info['abilities'][$type . 'sFolder'], $fileName);

        if(strpos($destination, "%worldname%") !== false){
            $replacement = "world";
            if($info['spec']['hasPropertiesFile']){
                $serverProperties = self::parseServerPropertiesFile($id);
                if(is_array($serverProperties) && isset($serverProperties['level-name'])){
                    $replacement = $serverProperties['level-name'];
                }
            }
            $destination = str_replace("%worldname%", $replacement, $destination);
        }

        return $destination;
    }
}