/**
 * CampaignSyncManager
 *
 * Orchestrates adaptive polling of the unified `sync/delta` endpoint across
 * the campaign workspace tabs (wiki, map, notes). Replaces the per-partial
 * inline timers and cursors.
 *
 * Usage:
 *   const manager = createCampaignSyncManager({
 *     campaignId,
 *     syncDeltaUrl,
 *     snapshotUrls: { note, pin, wiki },
 *     initialCursors: { note, pin, wiki },
 *     initialActiveEntity: 'note' | 'pin' | 'wiki' | null,
 *     pollIntervalActiveMs: 5000,
 *     pollIntervalInactiveMs: 60000,
 *   });
 *
 *   manager.registerEntity('note', {
 *     applyChange(change) { ... },
 *     onStatsUpdate(stats) { ... },
 *     onReset(items, deltaCursor) { ... },
 *   });
 *   manager.start();
 */

export function createCampaignSyncManager(config) {
    const self = {
        campaignId: config.campaignId,
        syncDeltaUrl: config.syncDeltaUrl,
        snapshotUrls: config.snapshotUrls || {},
        initialCursors: config.initialCursors || {},
        pollIntervalActiveMs: config.pollIntervalActiveMs ?? 5000,
        pollIntervalInactiveMs: config.pollIntervalInactiveMs ?? 60000,

        cursors: {},
        campaignStats: null,
        activeEntity: config.initialActiveEntity || null,
        isVisible: document.visibilityState === 'visible',
        syncing: false,
        timer: null,
        entities: {},
        consecutiveErrors: 0,
        backoffUntil: 0,
        channel: null,
        lastSharedSyncAt: {},

        init() {
            self.cursors = { ...self.initialCursors };
            self.initBroadcastChannel();
        },

        initBroadcastChannel() {
            if (typeof BroadcastChannel === 'undefined' || !self.campaignId) {
                return;
            }
            self.channel = new BroadcastChannel(`campaign-sync:${self.campaignId}`);
            self.channel.onmessage = (event) => {
                const msg = event.data;
                if (!msg || msg.type !== 'delta') {
                    return;
                }
                self.lastSharedSyncAt[msg.scopeKey] = msg.timestamp || Date.now();
                const entity = self.entities[msg.entityType];
                if (Array.isArray(msg.changes) && entity && entity.applyChange) {
                    for (const change of msg.changes) {
                        entity.applyChange(change);
                    }
                }
                if (msg.nextCursor && msg.scopeKey === self.syncScopeKey(msg.entityType)) {
                    self.cursors[msg.entityType] = msg.nextCursor;
                }
                if (msg.campaignStats) {
                    self.updateCampaignStats(msg.campaignStats);
                }
            };
        },

        syncScopeKey(entityType) {
            if (entityType === 'pin') {
                return `pin:${self.snapshotUrls.pin || ''}`;
            }
            return entityType;
        },

        wasRecentlySyncedBySibling(entityType) {
            const key = self.syncScopeKey(entityType);
            const lastAt = self.lastSharedSyncAt[key] || 0;
            const interval = self.isVisible
                ? self.pollIntervalActiveMs
                : self.pollIntervalInactiveMs;
            return Date.now() - lastAt < interval * 0.8;
        },

        broadcastDelta(entityType, changes, nextCursor, campaignStats) {
            const scopeKey = self.syncScopeKey(entityType);
            const timestamp = Date.now();
            self.lastSharedSyncAt[scopeKey] = timestamp;
            if (self.channel) {
                self.channel.postMessage({
                    type: 'delta',
                    scopeKey,
                    entityType,
                    changes,
                    nextCursor,
                    campaignStats,
                    timestamp,
                });
            }
        },

        applyBackoff(response = null) {
            let delayMs = 0;
            if (response && response.status === 429) {
                const retryAfter = Number(response.headers?.get('Retry-After'));
                if (Number.isFinite(retryAfter) && retryAfter > 0) {
                    delayMs = retryAfter * 1000;
                }
            }
            if (delayMs <= 0) {
                delayMs = Math.min(
                    self.pollIntervalActiveMs * Math.pow(2, self.consecutiveErrors),
                    120000
                );
            }
            const jitter = Math.floor(Math.random() * Math.min(delayMs * 0.2, 5000));
            self.backoffUntil = Date.now() + delayMs + jitter;
            self.consecutiveErrors = Math.min(self.consecutiveErrors + 1, 6);
        },

        resetBackoff() {
            self.consecutiveErrors = 0;
            self.backoffUntil = 0;
        },

        registerEntity(entityType, handlers) {
            self.entities[entityType] = {
                applyChange: handlers.applyChange || null,
                onStatsUpdate: handlers.onStatsUpdate || null,
                onReset: handlers.onReset || null,
            };

            if (!self.cursors[entityType]) {
                self.cursors[entityType] = null;
            }


            if (entityType === self.activeEntity) {
                self.syncActiveEntity();
            }
        },

        setActiveEntity(entityType) {
            self.activeEntity = entityType;
            self.syncActiveEntity();
            self.restartTimer();
        },

        start() {
            self.restartTimer();
        },

        stop() {
            if (self.timer) {
                clearInterval(self.timer);
                self.timer = null;
            }
        },

        handleVisibilityChange() {
            self.isVisible = document.visibilityState === 'visible';
            self.restartTimer();
            if (self.isVisible && self.activeEntity) {
                self.syncActiveEntity();
            }
        },

        updateCampaignStats(stats) {
            self.campaignStats = stats;
            const event = new CustomEvent('campaign-stats-updated', {
                detail: stats,
                bubbles: true,
            });
            window.dispatchEvent(event);

            Object.values(self.entities).forEach((entity) => {
                if (entity.onStatsUpdate) {
                    entity.onStatsUpdate(stats);
                }
            });
        },

        restartTimer() {
            self.stop();
            const interval = self.isVisible
                ? self.pollIntervalActiveMs
                : self.pollIntervalInactiveMs;
            self.timer = setInterval(() => self.poll(), interval);
        },

        poll() {
            if (self.syncing || Date.now() < self.backoffUntil) {
                return;
            }
            if (self.activeEntity) {
                if (self.wasRecentlySyncedBySibling(self.activeEntity)) {
                    return;
                }
                self.syncActiveEntity();
                return;
            }
            // If no active entity, still try to sync maps if registered
            if (self.entities['map'] && !self.wasRecentlySyncedBySibling('map')) {
                self.syncMapsOnly();
            }
        },

        async syncMapsOnly() {
            if (self.syncing || !self.entities['map'] || Date.now() < self.backoffUntil) {
                return;
            }
            self.syncing = true;
            try {
                let mapCursor = self.cursors['map'] || null;
                let mapHasMore = true;
                let mapPages = 0;
                let mapData = null;
                const collectedChanges = [];
                while (mapHasMore && mapPages < 5) {
                    mapPages++;
                    const mapUrl = new URL(self.syncDeltaUrl, window.location.origin);
                    mapUrl.searchParams.set('entity_type', 'map');
                    if (mapCursor) {
                        mapUrl.searchParams.set('cursor', mapCursor);
                    }
                    const mapResp = await fetch(mapUrl, { headers: { Accept: 'application/json' } });
                    if (!mapResp.ok) {
                        self.applyBackoff(mapResp);
                        break;
                    }
                    self.resetBackoff();
                    mapData = await mapResp.json();
                    if (mapData.reset_required) {
                        await self.handleReset();
                        break;
                    }
                    const mapChanges = mapData.changes || [];
                    const mapEntity = self.entities['map'];
                    for (const change of mapChanges) {
                        collectedChanges.push(change);
                        if (mapEntity && mapEntity.applyChange) {
                            mapEntity.applyChange(change);
                        }
                    }
                    self.cursors['map'] = mapData.next_cursor ?? mapCursor;
                    mapCursor = self.cursors['map'];
                    mapHasMore = !!mapData.has_more;
                }
                if (mapData && !mapData.reset_required) {
                    self.broadcastDelta('map', collectedChanges, self.cursors['map'], mapData.campaign_stats || null);
                }
                if (mapData && mapData.campaign_stats) {
                    self.updateCampaignStats(mapData.campaign_stats);
                }
            } catch (e) {
                self.applyBackoff();
            } finally {
                self.syncing = false;
            }
        },

        async syncActiveEntity() {
            if (self.syncing || !self.activeEntity || Date.now() < self.backoffUntil) {
                return;
            }

            self.syncing = true;
            let generationChanged = false;
            let data = null;

            try {
                const entityType = self.activeEntity;
                let cursor = self.cursors[entityType] || null;
                let hasMore = true;
                let pagesProcessed = 0;
                const collectedChanges = [];


                while (hasMore && pagesProcessed < 5) {
                    pagesProcessed++;

                    const url = new URL(self.syncDeltaUrl, window.location.origin);
                    url.searchParams.set('entity_type', entityType);
                    if (cursor) {
                        url.searchParams.set('cursor', cursor);
                    }


                    const response = await fetch(url, {
                        headers: { Accept: 'application/json' },
                    });

                    if (!response.ok) {
                        self.applyBackoff(response);
                        throw new Error(
                            `Sincronizzazione ${entityType} non riuscita (${response.status}).`
                        );
                    }

                    self.resetBackoff();
                    data = await response.json();


                    if (data.reset_required) {
                        generationChanged = true;
                        break;
                    }

                    const changes = data.changes || [];
                    const entity = self.entities[entityType];
                    for (const change of changes) {
                        collectedChanges.push(change);
                        if (entity && entity.applyChange) {
                            entity.applyChange(change);
                        }
                    }

                    self.cursors[entityType] = data.next_cursor ?? cursor;
                    cursor = self.cursors[entityType];
                    hasMore = !!data.has_more;
                }

                if (data && !generationChanged) {
                    self.broadcastDelta(entityType, collectedChanges, self.cursors[entityType], data.campaign_stats || null);
                }

                // Also sync maps when on map tab (pins) to keep map list up to date
                if (entityType === 'pin' && self.entities['map']) {
                    try {
                        let mapCursor = self.cursors['map'] || null;
                        let mapHasMore = true;
                        let mapPages = 0;
                        let mapData = null;
                        while (mapHasMore && mapPages < 5) {
                            mapPages++;
                            const mapUrl = new URL(self.syncDeltaUrl, window.location.origin);
                            mapUrl.searchParams.set('entity_type', 'map');
                            if (mapCursor) {
                                mapUrl.searchParams.set('cursor', mapCursor);
                            }
                            const mapResp = await fetch(mapUrl, { headers: { Accept: 'application/json' } });
                            if (!mapResp.ok) {
                                self.applyBackoff(mapResp);
                                break;
                            }
                            mapData = await mapResp.json();
                            if (mapData.reset_required) {
                                generationChanged = true;
                                break;
                            }
                            const mapChanges = mapData.changes || [];
                            const mapEntity = self.entities['map'];
                            for (const change of mapChanges) {
                                if (mapEntity && mapEntity.applyChange) {
                                    mapEntity.applyChange(change);
                                }
                            }
                            self.cursors['map'] = mapData.next_cursor ?? mapCursor;
                            mapCursor = self.cursors['map'];
                            mapHasMore = !!mapData.has_more;
                        }
                        if (!data && mapData && mapData.campaign_stats) {
                            self.updateCampaignStats(mapData.campaign_stats);
                        }
                    } catch (e) {
                    }
                }


                if (generationChanged) {
                    await self.handleReset();
                } else if (data && data.campaign_stats) {
                    self.updateCampaignStats(data.campaign_stats);
                } else if (!data && self.cursors['map']) {
                    // try to get stats
                }
            } catch (error) {
                if (Date.now() >= self.backoffUntil) {
                    self.applyBackoff();
                }
            } finally {
                self.syncing = false;
            }
        },

        async handleReset() {
            const promises = Object.keys(self.entities).map((entityType) => {
                const entity = self.entities[entityType];
                if (!entity.onReset) {
                    return null;
                }
                return self.fetchSnapshot(entityType);
            });

            await Promise.all(promises);
            try {
                const url = new URL(self.syncDeltaUrl, window.location.origin);
                if (self.activeEntity) {
                    url.searchParams.set('entity_type', self.activeEntity);
                } else if (Object.keys(self.entities).length > 0) {
                    url.searchParams.set('entity_type', Object.keys(self.entities)[0]);
                } else {
                    return;
                }
                const response = await fetch(url, { headers: { Accept: 'application/json' } });
                if (response.ok) {
                    const data = await response.json();
                    if (data && data.campaign_stats) {
                        self.updateCampaignStats(data.campaign_stats);
                    }
                }
            } catch (e) {
            }
        },

        async fetchSnapshot(entityType) {
            const snapshotUrl = self.snapshotUrls[entityType] || null;
            if (!snapshotUrl) {
                return;
            }


            const entity = self.entities[entityType];
            let cursor = null;
            let hasMore = true;
            const items = [];
            let deltaCursor = null;

            while (hasMore) {
                const url = new URL(snapshotUrl, window.location.origin);
                if (cursor) {
                    url.searchParams.set('cursor', cursor);
                }

                const response = await fetch(url, {
                    headers: { Accept: 'application/json' },
                });

                if (!response.ok) {
                    throw new Error(
                        `Snapshot ${entityType} non riuscita (${response.status}).`
                    );
                }

                const data = await response.json();

                if (data.reset_required) {
                    throw new Error(
                        `La campagna è stata reimpostata durante la snapshot ${entityType}.`
                    );
                }

                const pageItems = data.items || [];
                items.push(...pageItems);

                cursor = data.next_cursor || null;
                hasMore = !!data.has_more;
                if (data.delta_cursor) {
                    deltaCursor = data.delta_cursor;
                }
            }

            self.cursors[entityType] = deltaCursor ?? (data && data.delta_cursor ? data.delta_cursor : self.cursors[entityType]);


            if (entity && entity.onReset) {
                entity.onReset(items, self.cursors[entityType]);
            }
        },
    };

    return self;
}
