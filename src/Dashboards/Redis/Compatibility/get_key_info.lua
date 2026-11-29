-- Everything the key lists and the analysis show about one key, in a single round trip.
-- KEYS[1] - the key
-- ARGV[1] - "access" also returns how the key is used: the LFU counter and the idle time (Hot keys tab)
--
-- Returns { ttl, type, memory, items } or, with "access", { ttl, type, memory, items or false, freq, idle }.

local key = KEYS[1]

-- A command that may be refused (MEMORY on old servers, OBJECT FREQ outside LFU, ...) gives the fallback instead.
local function try(fallback, ...)
    local ok, result = pcall(redis.call, ...)

    return ok and result or fallback
end

-- Read first: on servers without CLIENT NO-TOUCH (< 7.2) the item count below counts as a use of the key.
local freq, idle

if ARGV[1] == "access" then
    freq = try(-1, "OBJECT", "FREQ", key)
    idle = try(-1, "OBJECT", "IDLETIME", key)
end

local ttl = redis.call("TTL", key)
local key_type = redis.call("TYPE", key)["ok"]
local memory = try(0, "MEMORY", "USAGE", key)

local length_commands = {
    set = "SCARD",
    list = "LLEN",
    zset = "ZCARD",
    hash = "HLEN",
    stream = "XLEN",
    vectorset = "VCARD",
}

local items
local length_command = length_commands[key_type]

if length_command then
    items = try(nil, length_command, key)
end

if freq ~= nil then
-- A nil would end the reply early, false (a null reply) keeps freq and idle in place.
    return { ttl, key_type, memory, items or false, freq, idle }
end

return { ttl, key_type, memory, items }
