-- Микросекунды Redis TIME точно представимы в double для текущей эпохи.
local t = redis.call('TIME')
local now = t[1]*1000000+t[2]
local key = KEYS[1]
redis.call('ZREMRANGEBYSCORE',key,'-inf',now-86400000000)
local function wait(limit,span)
    -- N-я запись с конца остаётся границей и после снижения лимита.
    local entry = redis.call('ZREVRANGE',key,limit-1,limit-1,'WITHSCORES')
    if not entry[2] then return 0 end
    return math.max(0,tonumber(entry[2])+span-now)
end
local delay = math.max(wait(tonumber(ARGV[1]),60000000),wait(tonumber(ARGV[2]),86400000000))
if delay>0 then return math.ceil(delay/1000) end
if redis.call('ZADD',key,'NX',now,ARGV[3])~=1 then return -1 end
redis.call('EXPIRE',key,86401)
return 0
