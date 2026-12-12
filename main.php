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
    private static $invalidBackupTimeWarned = [];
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
            "logServerMessages"      => true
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
    /**
     * Creates a minecraft server.
     *
     * @param array $version An array optionally specifying a type, version, specialVersion and channel.
     * @param array $serverData An array of overrides to the default server information such as the servers name, memory and more, see the github readme Server Data section.
     * @return string|false The id of the server on success or false on failure.
     */
    public static function createServer(array $version=[], array $serverData=[]):string|false{
        $version = self::makeVersionInfo($version);
        if(!is_array($version)){
            mklog(2, "Failed to populate version information");
            return false;
        }

        $customArgsWereSpecified = isset($serverData['run']['customArgs']) && is_string($serverData['run']['customArgs']);

        if(isset($serverData['configVersion'])){unset($serverData['configVersion']);}
        if(isset($serverData['version'])){unset($serverData['version']);}

        $defaultServerData = self::serverTypeInfo($version['type'], $version['version'], $version['specialVersion']);
        if(!is_array($defaultServerData)){
            mklog(2, "Unknown server type " . $version['type']);
            return false;
        }
        unset($version);
        $defaultServerData['name'] = ucfirst($defaultServerData['version']['type']) . " Server " . date("Y-m-d H:i:s");

        $serverData = self::appendData($defaultServerData, $serverData);
        unset($defaultServerData);
        
        $serversPath = self::serverDir();
        $server = 1;
        while($server < 999){
            $server = str_pad($server,3,"0",STR_PAD_LEFT);
            if(file_exists(self::joinPath($serversPath, $server))){
                $server ++;
            }
            else{
                break;
            }
        }

        if(is_int($server)){
            mklog(2, 'It is suspected that the maximum number of servers has been reached (999)');
            return false;
        }

        mklog(1, 'Creating server with id ' . $server);

        $serverDir = self::joinPath($serversPath, $server);
        
        if(!files::mkFolder($serverDir)){
            mklog(2, 'Failed to create server folder');
            return false;
        }

        if(is_string($serverData['setup']['installerFunction'])){
            if(!self::saferEval(self::tagServerInfo($serverData['setup']['installerFunction'], $serverData['version'], $serverDir))){
                mklog(2, "Failed to run installerFunction");
                return false;
            }
        }

        if(!self::runJarPathFunction($serverData, $serverDir)){
            return false;
        }

        $serverData = self::setJavaVersions($serverData);

        if(!$customArgsWereSpecified){
            $serverData['run']['customArgs'] .= self::defaultArgs($serverData['version']['type'], $serverData['version']['version'], $serverData['version']['specialVersion']);
        }

        if($serverData['spec']['hasEula']){
            if(!files::mkFile(self::joinPath($serverDir, "eula.txt"), "eula=true")){
                mklog(2, "Failed to write eula.txt");
                return false;
            }
        }

        if(!self::setServerInfo($server, $serverData)){
            mklog(2, 'Failed to save server information');
            return false;
        }

        if($serverData['setup']['startServerToMakeConfigFiles']){
            mklog(1, "Pre-running server " . $server . " to generate config files");

            if(!self::manage($server, "start", "prerun")){
                mklog(2, "Failed to pre-start server " . $server);
                return false;
            }

            foreach(["online", "stopped"] as $state){
                $tries = 0;
                while(self::serverStatus($server) !== $state){
                    sleep(1);
                    $tries ++;

                    if($tries > 60){
                        mklog(2, "Failed to pre-start server " . $server . " (waiting for " . $state . ")");
                        return false;
                    }
                }

                if($state === "online"){
                    if(!self::stop($server)){
                        mklog(2, "Failed to pre-start server " . $server . " (sending stop command)");
                        return false;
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
                mklog(2, "Failed to edit server.properties");
                return false;
            }
        }

        foreach([
            "bind" => "0.0.0.0:21" . $server,
            "port" => (int) ("21" . $server),
            "host" => "0.0.0.0",
        ] as $setting => $value){
            if(isset($serverData['specialSettings'][$setting]) && is_array($serverData['specialSettings'][$setting])){
                if(!self::specialSetting($server, $setting, "write", $value, true, true)){
                    mklog(2, "Failed to edit custom " . $setting . " setting");
                    return false;
                }
            }
        }

        return $server;
    }
    /**
     * Updates a server.
     *
     * @param string $id The id of the minecraft server.
     * @param array $version An array optionally specifying the version, special version or channel to use for the update.
     * @param boolean $keepArgs If the server type has a way of getting default JVM arguments, setting this to true will preserve the customArgs (it will not update them).
     * @return boolean Weather the update was successful or not.
     */
    public static function updateServer(string $id, array $version=[], bool $keepArgs=false):bool{
        $serverData = self::serverInfo($id);
        if(!is_array($serverData)){
            return false;
        }

        $version['type'] = $serverData['version']['type'];

        $serverData['version'] = self::makeVersionInfo($version);

        if(!is_array($serverData['version']) || $serverData['version']['type'] !== $version['type']){
            return false;
        }

        unset($version);

        $serverDir = self::serverDir($id);
        if(!is_string($serverDir)){
            return false;
        }

        if(!self::runJarPathFunction($serverData, $serverDir)){
            return false;
        }

        if(!$keepArgs){
            // Added once, updating again doesn't repeat them.
            $defaultArgs = trim(self::defaultArgs($serverData['version']['type'], $serverData['version']['version'], $serverData['version']['specialVersion']));
            if($defaultArgs !== "" && !str_contains($serverData['run']['customArgs'], $defaultArgs)){
                $serverData['run']['customArgs'] = trim($serverData['run']['customArgs'] . " " . $defaultArgs);
            }
        }

        $serverData = self::setJavaVersions($serverData);

        return self::setServerInfo($id, $serverData);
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
                    mklog(2, "Failed to run getLatest specialVersion function");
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
     * @return array|null The list of versions matching the criteria on success or false on failure.
     */
    public static function listVersions(string $type, ?string $channel=null, ?string $after=null):?array{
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

        if(is_string($after)){
            foreach($versions as $key => $version){
                $comparison = self::compareMinecraftVersions($version, $after);
                if($comparison === -2){
                    mklog(2, "Comparison failed");
                    return [];
                }
                if($comparison !== 1){
                    unset($versions[$key]);
                }
            }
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

            if(!self::multiTypeWrite($settingFile, $settingInfo['format'], $existingData, true)){
                mklog(2,"Failed to save " . $settingFile);
                return null;
            }

            return true;
        }

        return $result;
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
            if($serverInfo['spec']['hasPropertiesFile']){
                $properties = self::parseServerPropertiesFile($id);
                if(is_array($properties) && isset($properties['server-port'])){
                    $port = $properties['server-port'];
                }
            }
            
            if(!isset($port)){
                $port = "21" . $id;
            }
            
            return network::ping('localhost',$port,$timeout);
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

        if(time() - self::$lastAutoBackupCheck >= 30){
            self::$lastAutoBackupCheck = time();
            self::manager_scheduleAutoBackups();
        }
        self::manager_runBackupJobs();

        self::$bypassCommunicatorRunRequrement = false;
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
                "function" => "mcservers::manager_run",
                "args" => [
                    "--0",
                    "--1",
                    "--2"
                ],
                "defArgs" => [
                    2 => null
                ]
            ],

            "getManagerStates" => [
                "function" => "mcservers::manager_getServerStates",
                "args" => [
                    "--0",
                ],
                "defArgs" => [
                    0 => false
                ]
            ],

            "listVersions" => [
                "function" => "mcservers::listVersions",
                "args" => [
                    "--0",
                    "--1",
                    "--2"
                ],
                "defArgs" => [
                    1 => null,
                    2 => null
                ]
            ],
            "listSpecialVersions" => [
                "function" => "mcservers::listSpecialVersions",
                "args" => [
                    "--0",
                    "--1",
                    "--2"
                ],
                "defArgs" => [
                    2 => null
                ]
            ],
            "listChannels" => [
                "function" => "mcservers::listChannels",
                "args" => [
                    "--0"
                ]
            ],
            "serverInfo" => [
                "function" => "mcservers::serverInfo",
                "args" => [
                    "--0",
                ]
            ],
            "serverDir" => [
                "function" => "mcservers::serverDir",
                "args" => [
                    "--0",
                ],
                "defArgs" => [
                    0 => ""
                ]
            ],
            "deleteServer" => [
                "function" => "mcservers::deleteServer",
                "args" => [
                    "--0",
                    true
                ]
            ],
            "createServer" => [
                "function" => "mcservers::createServer",
                "args" => [
                    "--0",
                    "--1"
                ],
                "defArgs" => [
                    0 => [],
                    1 => []
                ]
            ],
            "updateServer" => [
                "function" => "mcservers::updateServer",
                "args" => [
                    "--0",
                    "--1",
                    "--2"
                ],
                "defArgs" => [
                    1 => [],
                    2 => false
                ]
            ],
            "whatIsTheStartCommand" => [
                "function" => "mcservers::whatIsTheStartCommand",
                "args" => [
                    "--0",
                ]
            ],
            "serverPropertiesFileInfo" => [
                "function" => "mcservers::serverPropertiesFileInfo"
            ],
            "parseServerPropertiesFile" => [
                "function" => "mcservers::parseServerPropertiesFile",
                "args" => [
                    "--0",
                ]
            ],
            "writeServerPropertiesFile" => [
                "function" => "mcservers::writeServerPropertiesFile",
                "args" => [
                    "--0",
                    "--1"
                ]
            ],
            "listContents" => [
                "function" => "mcservers::listContents",
                "args" => [
                    "--0",
                    "--1"
                ]
            ],
            "addModrinthContentToServer" => [
                "function" => "mcservers::addModrinthContentToServer",
                "args" => [
                    "--0",
                    "--1",
                    "--2",
                    "--3"
                ]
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
                "gamePortSince" => null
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

        if($action === "start" && $extra === "prerun"){
            if($serverInfo['setup']['startServerToMakeConfigFiles']){
                if(network::ping("localhost", $serverInfo['spec']['defaultPort'], 0.100)){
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
            //Read log file for console
            $logFile = self::joinPath($serverDir, "logs", "latest.log");
            if(is_file($logFile)){
                $newLines = implode("\n", self::manager_readNewLogLines($logFile));
                if(!empty($newLines)){
                    $serverStats['newoutput'] .= $newLines . "\n";
                }
            }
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

            if($extra !== "prerun"){
                $repaired = self::repairRconProperties($id, $serverInfo);
                if($repaired !== []){
                    $serverStats['newoutput'] .= self::manager_message(2, "server.properties had lost its RCON settings, so mcservers couldn't tell when the server is online, set them again: " . implode(", ", $repaired), $id);
                }
            }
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
            if(@unlink($backupNameFile . ".rar") | @unlink($backupNameFile . ".json")){
                mklog(1, 'Overwriting backup ' . $backupName . ' of server ' . $id);
            }
            else{
                mklog(1, 'Creating backup ' . $backupName . ' of server ' . $id);
            }

            if(!files::ensureFolder(dirname($backupNameFile))){
                return [
                    'success' => false,
                    'error' => "Failed to create the backups folder"
                ];
            }

            $command = e_rar::createCmd($serverDir, $backupNameFile . ".rar");
            if(!is_string($command)){
                return [
                    'success' => false,
                    'error' => "Failed to get rar command, is RAR installed?"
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
            $localServerStats['backupFile'] = $backupNameFile . ".rar";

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
            $serverStats['newoutput'] .= self::manager_message(1, "Backup " . $name . ($delay > 0 ? " in " . self::durationText($delay) : "") . " queued", $id);
            if($serverStats['state'] === "online" && $delay > 0){
                self::manager_sendBackupWarnings($id, $delay);
            }
            return [
                'success' => true,
                'name' => $name
            ];
        }
        elseif($action === "cancelBackup"){
            if(!isset(self::$backupJobs[$id])){
                return [
                    'success' => false,
                    'error' => "This server has no backup waiting"
                ];
            }
            $job = self::$backupJobs[$id];
            if($job['phase'] === "stopping" || $job['phase'] === "backup"){
                return [
                    'success' => false,
                    'error' => "The backup has already started"
                ];
            }

            unset(self::$backupJobs[$id]);
            $serverStats['newoutput'] .= self::manager_message(1, "Backup " . $job['name'] . " cancelled", $id);
            if($serverStats['state'] === "online" && $job['firstWarningLeft'] !== null){
                self::manager_sendCommandToServer($id, "say The backup has been cancelled, the server is not restarting");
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
                    self::$serverStats[$id]['lastRconPingResult'] = network::ping("localhost", $serverPropertiesFile['rcon.port'], 0.100);
                }
            }
        }

        //MC ping
        self::$serverStats[$id]['lastPingResult'] = false;

        if(isset(self::$localServerStats[$id]['prerun']) && is_int(self::$localServerStats[$id]['prerun'])){
            self::$serverStats[$id]['lastPingResult'] = network::ping("localhost", self::$localServerStats[$id]['prerun'], 0.100);
        }
        elseif(isset($serverPropertiesFile['server-port'])){
            self::$serverStats[$id]['lastPingResult'] = network::ping("localhost", $serverPropertiesFile['server-port'], 0.100);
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

            self::$serverStats[$id]['lastPingResult'] = network::ping("localhost", $port, 0.100);
        }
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
    private static function manager_readNewLogLines(string $file):array{
        static $tracked = [];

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

    //Backups
    /**
     * The automatic backup settings a server gets when its mcserversInfo.json doesn't say otherwise.
     * - enabled: whether the server is backed up automatically.
     * - time: the time of day, 24 hour "HH:MM" in this computer's time zone.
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
            "keep" => [
                "daily" => 3,
                "weekly" => 1,
                "monthly" => 0
            ],
            "maxSizeGB" => 0,
            "skipIfUnused" => true,
            "warnPlayersMinutes" => 5
        ];
    }
    /**
     * A server's automatic backup settings, with defaults for anything it doesn't set.
     */
    private static function autoBackupSettings(array $serverInfo):array{
        $settings = self::autoBackupDefaults();
        if(isset($serverInfo['autoBackup']) && is_array($serverInfo['autoBackup'])){
            $settings = array_replace_recursive($settings, $serverInfo['autoBackup']);
        }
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
     * The most recent time a daily backup at a time of day was due, or null if the time isn't "HH:MM".
     */
    private static function lastAutoBackupSlot(string $timeOfDay, ?int $now=null):?int{
        if(preg_match('/^(\d{1,2}):(\d{2})$/', trim($timeOfDay), $m) !== 1 || (int) $m[1] > 23 || (int) $m[2] > 59){
            return null;
        }
        $now = $now ?? time();
        $slot = mktime((int) $m[1], (int) $m[2], 0, (int) date("n", $now), (int) date("j", $now), (int) date("Y", $now));
        if($slot > $now){
            $slot = mktime((int) $m[1], (int) $m[2], 0, (int) date("n", $now), (int) date("j", $now) - 1, (int) date("Y", $now));
        }
        return $slot;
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
        foreach(glob(self::joinPath($dir, "auto-*.rar")) ?: [] as $file){
            $name = basename($file, ".rar");
            $time = self::autoBackupTime($name);
            if($time !== null){
                $backups[$name] = $time;
                $sizes[$name] = (int) @filesize($file);
            }
        }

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

        foreach(array_keys($backups) as $name){
            $name = (string) $name;
            if(in_array($name, $keep, true)){
                continue;
            }
            $file = self::joinPath($dir, $name);
            if(@unlink($file . ".rar")){
                @unlink($file . ".json");
                mklog(1, "Deleted old automatic backup " . $name . " of server " . $id);
            }
            else{
                mklog(2, "Failed to delete old automatic backup " . $name . " of server " . $id);
            }
        }
    }
    /**
     * Reads the automatic backup state: for each server, the last time a backup was due (lastSlot) and whether it has been started since its last backup.
     */
    private static function autoBackupState():array{
        $backupsPath = self::settingPath("backupsPath");
        if(!is_string($backupsPath)){
            return [];
        }
        $state = json::readFile(self::joinPath($backupsPath, "autoBackups.json"), true, []);
        return is_array($state) ? $state : [];
    }
    private static function setAutoBackupState(string $id, string $key, mixed $value):void{
        $backupsPath = self::settingPath("backupsPath");
        if(!is_string($backupsPath)){
            return;
        }
        $file = self::joinPath($backupsPath, "autoBackups.json");
        $state = json::readFile($file, true, []);
        if(!is_array($state)){
            $state = [];
        }
        if(array_key_exists($key, $state[$id] ?? []) && $state[$id][$key] === $value){
            return;
        }
        $state[$id][$key] = $value;
        if(!json::writeFile($file, $state, true)){
            mklog(2, "Failed to save the automatic backup state");
        }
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
        $state = self::autoBackupState();

        foreach($servers as $id){
            $id = (string) $id;
            $info = self::serverInfo($id);
            if(!is_array($info)){
                continue;
            }
            $settings = self::autoBackupSettings($info);
            if(!$settings['enabled']){
                continue;
            }

            $slot = self::lastAutoBackupSlot((string) $settings['time']);
            if($slot === null){
                if(!isset(self::$invalidBackupTimeWarned[$id])){
                    self::$invalidBackupTimeWarned[$id] = true;
                    mklog(2, "Server " . $id . " has an invalid autoBackup time, it should be like \"04:00\"");
                }
                continue;
            }

            $lastSlot = $state[$id]['lastSlot'] ?? null;
            if(!is_int($lastSlot)){
                self::setAutoBackupState($id, "lastSlot", $slot);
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
            if($settings['skipIfUnused'] && !$running && ($state[$id]['usedSinceBackup'] ?? true) === false){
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
    private static function newBackupJob(string $name, bool $auto, int $delaySeconds, string $message=""):array{
        return [
            'name' => $name,
            'auto' => $auto,
            'message' => $message,
            'startAt' => time() + max(0, $delaySeconds),
            'phase' => "waiting",    // waiting (until startAt), queued (for another server's backup), stopping, backup
            'phaseSince' => time(),
            'firstWarningLeft' => null,
            'warnedAt' => [],
            'waitNoted' => false,
            'restartAfter' => false
        ];
    }
    /**
     * The server id whose backup is stopping or backing up, or null. Only one server does that at a time.
     */
    private static function busyBackupJob():?string{
        foreach(self::$backupJobs as $id => $job){
            if($job['phase'] === "stopping" || $job['phase'] === "backup"){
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
            'name' => $job['name'],
            'auto' => $job['auto'],
            'phase' => $job['phase'],
            'message' => $job['message'],
            'startAt' => $job['startAt'],
            'secondsLeft' => max(0, $job['startAt'] - time()),
            'waitingForAnotherBackup' => $job['phase'] === "queued" && $busy !== null && $busy !== $id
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
            $busy = self::busyBackupJob();
            if($busy !== null && $busy !== $id){
                if(!$job['waitNoted']){
                    $job['waitNoted'] = true;
                    self::manager_note($id, 1, "Waiting for the backup of server " . $busy . " to finish");
                    if($state === "online" && $job['warnedAt'] !== []){
                        self::manager_sendCommandToServer($id, "say The backup is waiting for another server's backup to finish");
                    }
                }
                return;
            }

            if($state === "stopped"){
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
            self::manager_finishBackupJob($id, $exit === 0, $exit === 0 ? "" : "The backup process failed (" . var_export($exit, true) . ")");
        }
    }
    /**
     * Warns players before a backup: the job's message (or a standard one) the first time, then at 30, 10, 5 and 1 minutes and 10 seconds.
     */
    private static function manager_sendBackupWarnings(string $id, int $left):void{
        $job = &self::$backupJobs[$id];

        if($job['firstWarningLeft'] === null){
            $job['firstWarningLeft'] = $left;
            self::manager_sendCommandToServer($id, "say " . ($job['message'] !== "" ? $job['message'] : "The server is restarting for a backup in " . self::durationText(self::roundedSeconds($left))));
            return;
        }

        foreach([1800, 600, 300, 60, 10] as $at){
            if($left <= $at && $at < $job['firstWarningLeft'] && !in_array($at, $job['warnedAt'], true)){
                $job['warnedAt'][] = $at;
                self::manager_sendCommandToServer($id, "say The server is restarting for a backup in " . self::durationText($at));
                break;
            }
        }
    }
    private static function manager_startBackupJobBackup(string $id):void{
        $result = self::manager_run($id, "backup", self::$backupJobs[$id]['name']);
        if(empty($result['success'])){
            self::manager_finishBackupJob($id, false, "Failed to start the backup: " . ($result['error'] ?? "unknown error"));
            return;
        }
        self::$backupJobs[$id]['phase'] = "backup";
        self::$backupJobs[$id]['phaseSince'] = time();
    }
    private static function manager_finishBackupJob(string $id, bool $success, string $error):void{
        $job = self::$backupJobs[$id];
        unset(self::$backupJobs[$id]);

        self::$backupResults[$id] = [
            'name' => $job['name'],
            'success' => $success,
            'error' => $error,
            'time' => time()
        ];

        if($success){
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

        $backupsPath = self::settingPath("backupsPath");
        if(is_string($backupsPath) && is_string($name)){
            $latestFile = self::joinPath($backupsPath, "latestBackups.json");
            $latestBackups = json::readFile($latestFile, true, []);
            if(is_array($latestBackups)){
                $latestBackups[$id] = $name;
                if(!json::writeFile($latestFile, $latestBackups, true)){
                    mklog(2, "Failed to write latest backups list");
                }
            }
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

        if(is_file(self::joinPath($backupsPath, $id, $backupName) . ".rar") && !$overwrite){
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
        if(!self::validateId($id,false)){
            return false;
        }
        
        $go = $silent;
        if(!$go){
            echo "Are you sure you want to delete server " . $id . "?";
            $go = user_input::yesNo();
        }

        if(!$go){
            return false;
        }

        $status = self::serverStatus($id);
        if(!is_string($status)){
            mklog(2, "Failed to get server status");
        }
        else{
            if($status !== "stopped"){
                if($status !== "online"){
                    mklog(2, "Unable to delete server as it is doing things");
                    return false;
                }

                if(!self::stop($id)){
                    mklog(2, "Failed to send stop command to server");
                    return false;
                }

                $start = time();
                while(self::serverStatus($id) !== "stopped"){
                    if(time() - $start > 20){
                        mklog(2, "The server did not stop in time");
                        return false;
                    }

                    sleep(2);
                }
            }
        }

        mklog(1, 'Deleting server ' . $id);

        $serversDir = self::serverDir();
        if(!is_string($serversDir)){
            mklog(2, 'Failed to read serversDir setting');
            return false;
        }

        if(!files::ensureFolder(self::joinPath($serversDir, "deleted"))){
            mklog(2, 'Failed to make deleted folder');
            return false;
        }

        if(!rename(self::joinPath($serversDir, $id), self::joinPath($serversDir, "deleted", $id . "-" . time()))){
            mklog(2, 'Failed to move server ' . $id . ' to deleted folder');
            return false;
        }

        return true;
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

        if(!files::ensureFolder($path)){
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
        return str_replace(['\\', '/'], DIRECTORY_SEPARATOR, $path);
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

        $results = modrinth_api::downloadFile($projectId, $versionId, $info['version']['version'], $loader);

        if(!is_array($results) || empty($results)){
            return "Failed.\nNo results returned or dependency incompatible with server.";
        }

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
            $contentFiles = glob($destination);
            foreach($contentFiles as $contentFile){
                // Skip the attribution files saved next to content added from Modrinth.
                if(str_ends_with($contentFile, ".json") && file_exists(substr($contentFile, 0, -5))){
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