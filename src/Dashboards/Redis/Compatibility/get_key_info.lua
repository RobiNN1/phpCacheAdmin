-- Everything the key lists and the analysis show about one key, in a single round trip.
-- KEYS[1] - the key
-- ARGV[1] - "access" also returns how the key is used: the LFU counter and the idle time (Hot keys tab)
--
-- Returns { ttl, type, memory, items } or, with "access", { ttl, type, memory, items or false, freq, idle }.
--
-- Runs once per key, so no closures or tables. A refused command (MEMORY on old servers, OBJECT FREQ outside LFU)
-- gives the fallback, redis.pcall returns an error reply instead of raising.

local key = KEYS[1]

-- Read first: on servers without CLIENT NO-TOUCH (< 7.2) the item count below counts as a use of the key.
local freq, idle

if ARGV[1] == "access" then
    freq = redis.pcall("OBJECT", "FREQ", key)
    idle = redis.pcall("OBJECT", "IDLETIME", key)

    if type(freq) ~= "number" then
        freq = -1
    end

    if type(idle) ~= "number" then
        idle = -1
    end
end

local ttl = redis.call("TTL", key)
local key_type = redis.call("TYPE", key)["ok"]
local memory = redis.pcall("MEMORY", "USAGE", key)

if type(memory) ~= "number" then
    memory = 0
end

local length_command

if key_type == "hash" then
    length_command = "HLEN"
elseif key_type == "list" then
    length_command = "LLEN"
elseif key_type == "set" then
    length_command = "SCARD"
elseif key_type == "zset" then
    length_command = "ZCARD"
elseif key_type == "stream" then
    length_command = "XLEN"
elseif key_type == "vectorset" then
    length_command = "VCARD"
end

local items

if length_command then
    items = redis.pcall(length_command, key)

    if type(items) ~= "number" then
        items = nil
    end
end

if freq ~= nil then
-- A nil would end the reply early, false (a null reply) keeps freq and idle in place.
    return { ttl, key_type, memory, items or false, freq, idle }
end

return { ttl, key_type, memory, items }
