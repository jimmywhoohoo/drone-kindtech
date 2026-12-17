document.addEventListener('DOMContentLoaded', () => {
  const toggle = document.querySelector('.mobile-toggle');
  const nav = document.querySelector('.nav-links');

  if (toggle && nav) {
    toggle.setAttribute('aria-expanded', 'false');
    toggle.addEventListener('click', () => {
      const isOpen = nav.classList.toggle('open');
      toggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
    });
    document.addEventListener('keydown', (e) => {
      if (e.key === 'Escape' && nav.classList.contains('open')) {
        nav.classList.remove('open');
        toggle.setAttribute('aria-expanded', 'false');
        toggle.focus();
      }
    });
  }

  // Interactive Satellite Map + LINZ Footprint Scanner + Client-Editable Polygon Corners
  const mapEl = document.getElementById('property-map');
  let pinnedLat = -37.78678;
  let pinnedLng = 175.27860;
  let hasCalculated = false;

  window.detectedBuilding = {
    lengthM: 0,
    widthM: 0,
    heightM: 0,
    areaM2: 0,
    perimeterM: 0,
    suburb: '',
    town: '',
    autoType: 'residential',
    found: false,
    customized: false
  };

  const TYPE_LABELS = {
    residential: 'Residential Home',
    commercial: 'Commercial / Office',
    industrial: 'Warehouse / Industrial'
  };

  // Client-side exact geodesic area, perimeter, and oriented LxW calculation for edited polygons
  const computePolygonMetrics = (latLngs) => {
    if (!latLngs || latLngs.length < 3) {
      return { areaM2: 0, perimeterM: 0, lengthM: 0, widthM: 0 };
    }
    const n = latLngs.length;
    let sLat = 0, sLng = 0;
    for (const [la, ln] of latLngs) { sLat += la; sLng += ln; }
    const lat0 = sLat / n;
    const lng0 = sLng / n;
    const rad = (lat0 * Math.PI) / 180;
    const mLat = 111132.92 - 559.82 * Math.cos(2 * rad);
    const mLng = 111412.84 * Math.cos(rad);

    const pts = latLngs.map(([la, ln]) => [(ln - lng0) * mLng, (la - lat0) * mLat]);
    let area = 0;
    let perim = 0;
    for (let i = 0; i < n; i++) {
      const [x1, y1] = pts[i];
      const [x2, y2] = pts[(i + 1) % n];
      area += (x1 * y2 - x2 * y1);
      perim += Math.hypot(x2 - x1, y2 - y1);
    }
    area = Math.abs(area) / 2;

    let bestArea = Infinity, bestLen = 0, bestWid = 0;
    for (let i = 0; i < n; i++) {
      const [x1, y1] = pts[i];
      const [x2, y2] = pts[(i + 1) % n];
      const dx = x2 - x1, dy = y2 - y1;
      if (Math.abs(dx) < 1e-6 && Math.abs(dy) < 1e-6) continue;
      const ang = -Math.atan2(dy, dx);
      const ca = Math.cos(ang), sa = Math.sin(ang);
      let minX = Infinity, maxX = -Infinity, minY = Infinity, maxY = -Infinity;
      for (const [px, py] of pts) {
        const rx = px * ca - py * sa;
        const ry = px * sa + py * ca;
        if (rx < minX) minX = rx;
        if (rx > maxX) maxX = rx;
        if (ry < minY) minY = ry;
        if (ry > maxY) maxY = ry;
      }
      const w = maxX - minX, h = maxY - minY;
      if (w * h < bestArea) {
        bestArea = w * h;
        bestLen = Math.max(w, h);
        bestWid = Math.min(w, h);
      }
    }

    return {
      areaM2: Math.max(1, Math.round(area)),
      perimeterM: Math.max(4, Math.round(perim)),
      lengthM: Math.max(1, Math.round(bestLen)),
      widthM: Math.max(1, Math.round(bestWid))
    };
  };

  let runEstimate = () => {};

  if (mapEl && typeof L !== 'undefined') {
    const map = L.map('property-map', { tap: true }).setView([pinnedLat, pinnedLng], 17);

    L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', {
      maxZoom: 19,
      attribution: 'Imagery &copy; Esri | Footprints &copy; LINZ'
    }).addTo(map);

    const marker = L.marker([pinnedLat, pinnedLng], { draggable: true }).addTo(map);
    const coordsEl = document.getElementById('pin-coords');
    const autoBadgeEl = document.getElementById('auto-type-badge');
    const editBtn = document.getElementById('edit-footprint-btn');
    const drawBtn = document.getElementById('draw-footprint-btn');
    const undoBtn = document.getElementById('undo-point-btn');
    const resetBtn = document.getElementById('reset-footprint-btn');

    let buildingLayer = null;
    let handlesGroup = L.layerGroup().addTo(map);
    let currentVertices = []; // [[lat, lng], ...] (open ring, no duplicate closing point)
    let isEditing = false;
    let isDrawing = false;
    let currentScanId = 0;

    const clearHandles = () => {
      handlesGroup.clearLayers();
    };

    const clearBuildingLayer = () => {
      if (buildingLayer) {
        map.removeLayer(buildingLayer);
        buildingLayer = null;
      }
      clearHandles();
    };

    const setModeUI = () => {
      if (editBtn) {
        editBtn.classList.toggle('active', isEditing);
        editBtn.textContent = isEditing ? 'Done Adjusting' : 'Adjust Corners';
      }
      if (drawBtn) {
        drawBtn.classList.toggle('active', isDrawing);
        drawBtn.textContent = isDrawing ? 'Finish Outline' : 'Draw Custom Area';
      }
      if (undoBtn) {
        undoBtn.style.display = isDrawing && currentVertices.length > 0 ? 'inline-block' : 'none';
      }
      if (resetBtn) {
        resetBtn.style.display = (isEditing || isDrawing || window.detectedBuilding.customized) ? 'inline-block' : 'none';
      }
    };

    const updateStatusFromCurrent = (labelPrefix = '✓ Full Building Highlighted') => {
      const b = window.detectedBuilding;
      const areaFmt = Number(b.areaM2).toLocaleString('en-NZ');
      const locStr = b.suburb ? ` • ${b.suburb}` : '';
      if (coordsEl) {
        coordsEl.innerHTML = `<strong style="color:var(--primary);">${labelPrefix}:</strong> ${b.lengthM}m × ${b.widthM}m &bull; <strong>${areaFmt} m²</strong> roof &bull; ${b.perimeterM}m perimeter${locStr}`;
      }
    };

    const renderPolygon = (customized = false) => {
      if (buildingLayer) {
        map.removeLayer(buildingLayer);
        buildingLayer = null;
      }
      if (currentVertices.length >= 3) {
        buildingLayer = L.polygon(currentVertices, {
          color: customized ? '#0369a1' : '#0284c7',
          weight: 3,
          fillColor: customized ? '#38bdf8' : '#0ea5e9',
          fillOpacity: 0.36,
          interactive: false
        }).addTo(map);
      } else if (currentVertices.length === 2) {
        buildingLayer = L.polyline(currentVertices, {
          color: '#0284c7',
          weight: 3,
          dashArray: '5 5',
          interactive: false
        }).addTo(map);
      }
    };

    const recalcFromVertices = (markCustom = true) => {
      if (currentVertices.length < 3) return;
      const m = computePolygonMetrics(currentVertices);
      window.detectedBuilding.lengthM = m.lengthM;
      window.detectedBuilding.widthM = m.widthM;
      window.detectedBuilding.areaM2 = m.areaM2;
      window.detectedBuilding.perimeterM = m.perimeterM;
      if (markCustom) {
        window.detectedBuilding.customized = true;
      }
      // Update pin to polygon centroid
      const cLat = currentVertices.reduce((s, p) => s + p[0], 0) / currentVertices.length;
      const cLng = currentVertices.reduce((s, p) => s + p[1], 0) / currentVertices.length;
      pinnedLat = cLat;
      pinnedLng = cLng;
      marker.setLatLng([cLat, cLng]);

      updateStatusFromCurrent(markCustom ? '✏️ Custom Footprint Updated' : '✓ Full Building Highlighted');
      setModeUI();
      if (hasCalculated) runEstimate();
    };

    const renderEditHandles = () => {
      clearHandles();
      if (!isEditing && !isDrawing) return;

      const vertexIcon = L.divIcon({
        className: 'vertex-handle',
        html: '<span class="vertex-dot"></span>',
        iconSize: [28, 28],
        iconAnchor: [14, 14]
      });
      const midIcon = L.divIcon({
        className: 'midpoint-handle',
        html: '<span class="midpoint-dot">+</span>',
        iconSize: [24, 24],
        iconAnchor: [12, 12]
      });

      currentVertices.forEach((pt, idx) => {
        const vm = L.marker(pt, { icon: vertexIcon, draggable: true, zIndexOffset: 500 }).addTo(handlesGroup);

        vm.on('drag', () => {
          const p = vm.getLatLng();
          currentVertices[idx] = [p.lat, p.lng];
          renderPolygon(true);
        });

        vm.on('dragend', () => {
          const p = vm.getLatLng();
          currentVertices[idx] = [p.lat, p.lng];
          renderPolygon(true);
          recalcFromVertices(true);
          renderEditHandles();
        });

        // Double-click/tap a corner to remove it (keeps minimum 3 corners)
        vm.on('dblclick', (e) => {
          L.DomEvent.stopPropagation(e);
          if (currentVertices.length > 3) {
            currentVertices.splice(idx, 1);
            renderPolygon(true);
            recalcFromVertices(true);
            renderEditHandles();
          }
        });
      });

      // Add "+" midpoint handles only on edges wide enough on screen (>= 36px) so they never overlap corner dots
      if (isEditing && currentVertices.length >= 3) {
        for (let i = 0; i < currentVertices.length; i++) {
          const p1 = currentVertices[i];
          const p2 = currentVertices[(i + 1) % currentVertices.length];
          const pxDist = map.latLngToLayerPoint(p1).distanceTo(map.latLngToLayerPoint(p2));
          if (pxDist < 36) continue;
          const mid = [(p1[0] + p2[0]) / 2, (p1[1] + p2[1]) / 2];
          const mm = L.marker(mid, { icon: midIcon, zIndexOffset: 400 }).addTo(handlesGroup);
          mm.on('click', (e) => {
            L.DomEvent.stopPropagation(e);
            currentVertices.splice(i + 1, 0, mid);
            renderPolygon(true);
            recalcFromVertices(true);
            renderEditHandles();
          });
        }
      }
    };

    const applyAutoType = (autoType, storeys, suburb, town) => {
      const estTypeEl = document.getElementById('est-type');
      const propTypeEl = document.getElementById('property-type');
      const estStoreysEl = document.getElementById('est-storeys');
      const suburbEl = document.getElementById('suburb');

      if (estTypeEl) estTypeEl.value = autoType;
      if (propTypeEl) {
        propTypeEl.value = autoType === 'industrial' ? 'Commercial' : autoType === 'commercial' ? 'Commercial' : 'Residential';
      }
      if (estStoreysEl && storeys) {
        estStoreysEl.value = String(Math.min(3, Math.max(1, storeys)));
      }
      if (suburbEl && (suburb || town)) {
        suburbEl.value = suburb && town && suburb.toLowerCase() !== town.toLowerCase()
          ? `${suburb}, ${town}`
          : (suburb || town);
      }
      if (autoBadgeEl) {
        autoBadgeEl.textContent = `Auto-detected: ${TYPE_LABELS[autoType] || autoType}`;
        autoBadgeEl.style.display = 'inline-block';
      }
    };

    const drawFallbackBox = (lat, lng) => {
      clearBuildingLayer();
      const bType = document.getElementById('est-type')?.value || 'residential';
      const dLat = bType === 'industrial' ? 0.00024 : bType === 'commercial' ? 0.00016 : 0.00009;
      const dLng = bType === 'industrial' ? 0.00032 : bType === 'commercial' ? 0.00022 : 0.00012;
      currentVertices = [
        [lat - dLat, lng - dLng],
        [lat - dLat, lng + dLng],
        [lat + dLat, lng + dLng],
        [lat + dLat, lng - dLng]
      ];
      renderPolygon(false);
      const m = computePolygonMetrics(currentVertices);
      window.detectedBuilding = {
        lengthM: m.lengthM,
        widthM: m.widthM,
        heightM: 0,
        areaM2: m.areaM2,
        perimeterM: m.perimeterM,
        suburb: '',
        town: '',
        autoType: bType,
        found: false,
        customized: false
      };

      if (coordsEl) {
        coordsEl.innerHTML = `<strong>Pinned Location:</strong> ${m.lengthM}m × ${m.widthM}m (~${m.areaM2} m²). Tap <strong>Adjust Corners</strong> or <strong>Draw Custom Area</strong> to shape it to your building.`;
      }
      if (isEditing) renderEditHandles();
      setModeUI();
    };

    const highlightBuilding = async (lat, lng, shouldFit = true) => {
      const scanId = ++currentScanId;
      isDrawing = false;
      clearBuildingLayer();
      if (coordsEl) {
        coordsEl.textContent = `Tracing exact NZ building outline at ${lat.toFixed(5)}, ${lng.toFixed(5)}...`;
      }

      try {
        const res = await fetch(`building.php?lat=${encodeURIComponent(lat)}&lng=${encodeURIComponent(lng)}`);
        const data = await res.json();
        if (scanId !== currentScanId) return;

        if (data && data.found && Array.isArray(data.rings) && data.rings.length > 0) {
          const outer = data.rings[0].slice();
          // Remove duplicate closing coordinate if present
          if (outer.length > 3) {
            const first = outer[0], last = outer[outer.length - 1];
            if (Math.abs(first[0] - last[0]) < 1e-7 && Math.abs(first[1] - last[1]) < 1e-7) {
              outer.pop();
            }
          }
          currentVertices = outer;
          renderPolygon(false);

          if (shouldFit && buildingLayer) {
            map.fitBounds(buildingLayer.getBounds(), { padding: [36, 36], maxZoom: 19 });
          }

          window.detectedBuilding = {
            lengthM: data.lengthM || 18,
            widthM: data.widthM || 12,
            heightM: 0,
            areaM2: data.areaM2 || 200,
            perimeterM: data.perimeterM || 60,
            suburb: data.suburb || '',
            town: data.town || '',
            autoType: data.autoType || 'residential',
            found: true,
            customized: false
          };

          applyAutoType(data.autoType || 'residential', data.suggestedStoreys || 1, data.suburb, data.town);
          updateStatusFromCurrent('✓ Full Building Highlighted');
          if (isEditing) renderEditHandles();
          setModeUI();
          if (hasCalculated) runEstimate();
          return;
        }
      } catch {
        // Fallback below
      }

      if (scanId !== currentScanId) return;
      drawFallbackBox(lat, lng);
      if (hasCalculated) runEstimate();
    };

    const updateCoords = (lat, lng, shouldFit = true) => {
      pinnedLat = lat;
      pinnedLng = lng;
      marker.setLatLng([lat, lng]);
      highlightBuilding(lat, lng, shouldFit);
    };

    // Toolbar buttons: Adjust Corners, Draw Custom Area, Undo Point, Reset Auto
    if (editBtn) {
      editBtn.addEventListener('click', () => {
        if (isDrawing) {
          isDrawing = false;
        }
        isEditing = !isEditing;
        if (isEditing && currentVertices.length < 3) {
          drawFallbackBox(pinnedLat, pinnedLng);
        }
        renderEditHandles();
        setModeUI();
        if (isEditing && coordsEl) {
          coordsEl.innerHTML = `<strong style="color:var(--primary);">✏️ Editing Footprint:</strong> Drag any white corner dot to resize, tap a teal <strong>+</strong> to add a corner, or double-tap a corner to remove it.`;
        } else if (currentVertices.length >= 3) {
          updateStatusFromCurrent(window.detectedBuilding.customized ? '✏️ Custom Footprint Ready' : '✓ Full Building Highlighted');
        }
      });
    }

    if (drawBtn) {
      drawBtn.addEventListener('click', () => {
        if (!isDrawing) {
          isEditing = false;
          isDrawing = true;
          currentVertices = [];
          clearBuildingLayer();
          setModeUI();
          if (coordsEl) {
            coordsEl.innerHTML = `<strong style="color:var(--primary);">Drawing Custom Area:</strong> Tap around each corner of your building or section (3+ corners), then tap <strong>Finish Outline</strong>.`;
          }
        } else {
          isDrawing = false;
          if (currentVertices.length >= 3) {
            renderPolygon(true);
            recalcFromVertices(true);
            isEditing = true;
            renderEditHandles();
          } else {
            highlightBuilding(pinnedLat, pinnedLng, false);
          }
          setModeUI();
        }
      });
    }

    if (undoBtn) {
      undoBtn.addEventListener('click', () => {
        if (isDrawing && currentVertices.length > 0) {
          currentVertices.pop();
          renderPolygon(true);
          renderEditHandles();
          setModeUI();
        }
      });
    }

    if (resetBtn) {
      resetBtn.addEventListener('click', () => {
        isEditing = false;
        isDrawing = false;
        window.detectedBuilding.customized = false;
        highlightBuilding(pinnedLat, pinnedLng, true);
        setModeUI();
      });
    }

    marker.on('dragend', () => {
      isEditing = false;
      isDrawing = false;
      const pos = marker.getLatLng();
      updateCoords(pos.lat, pos.lng, true);
    });

    map.on('click', (e) => {
      if (isDrawing) {
        currentVertices.push([e.latlng.lat, e.latlng.lng]);
        renderPolygon(true);
        renderEditHandles();
        if (currentVertices.length >= 3) {
          recalcFromVertices(true);
        } else if (coordsEl) {
          coordsEl.innerHTML = `<strong style="color:var(--primary);">Drawing Custom Area:</strong> ${currentVertices.length} corner(s) placed. Tap at least ${3 - currentVertices.length} more corner(s).`;
        }
        setModeUI();
        return;
      }
      if (isEditing) {
        // Ignore random map taps while dragging corners so user doesn't lose their custom edits accidentally
        return;
      }
      updateCoords(e.latlng.lat, e.latlng.lng, true);
    });

    // Address search via OpenStreetMap Nominatim (NZ scoped)
    const searchBtn = document.getElementById('search-btn');
    const searchInput = document.getElementById('address-search');
    if (searchBtn && searchInput) {
      const doSearch = async () => {
        const q = searchInput.value.trim();
        if (!q) return;
        isEditing = false;
        isDrawing = false;
        searchBtn.disabled = true;
        searchBtn.textContent = '...';
        try {
          const res = await fetch(`https://nominatim.openstreetmap.org/search?format=json&countrycodes=nz&limit=1&q=${encodeURIComponent(q)}`);
          const data = await res.json();
          if (data && data.length > 0) {
            const lat = parseFloat(data[0].lat);
            const lon = parseFloat(data[0].lon);
            map.setView([lat, lon], 18);
            updateCoords(lat, lon, true);
            const suburbField = document.getElementById('suburb');
            if (suburbField && !suburbField.value) suburbField.value = q;
          } else if (coordsEl) {
            coordsEl.textContent = 'Address not found. Try adding the suburb (e.g. Hamilton) or tap directly on your roof.';
          }
        } catch {
          if (coordsEl) coordsEl.textContent = 'Search unavailable. Tap directly on your roof on the map.';
        } finally {
          searchBtn.disabled = false;
          searchBtn.textContent = 'Find';
        }
      };

      searchBtn.addEventListener('click', doSearch);
      searchInput.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') {
          e.preventDefault();
          doSearch();
        }
      });
    }

    // "My Location" GPS button
    const locateBtn = document.getElementById('locate-btn');
    if (locateBtn && navigator.geolocation) {
      locateBtn.addEventListener('click', () => {
        isEditing = false;
        isDrawing = false;
        locateBtn.textContent = 'Locating...';
        navigator.geolocation.getCurrentPosition(
          (pos) => {
            locateBtn.textContent = 'My Location';
            const { latitude, longitude } = pos.coords;
            map.setView([latitude, longitude], 18);
            updateCoords(latitude, longitude, true);
          },
          () => {
            locateBtn.textContent = 'My Location';
            if (coordsEl) coordsEl.textContent = 'Could not access GPS location. Search your address or tap the map.';
          },
          { enableHighAccuracy: true, timeout: 8000 }
        );
      });
    }

    const estTypeEl = document.getElementById('est-type');
    if (estTypeEl) {
      estTypeEl.addEventListener('change', () => {
        if (!window.detectedBuilding.found && !window.detectedBuilding.customized) {
          drawFallbackBox(pinnedLat, pinnedLng);
        }
        if (hasCalculated) runEstimate();
      });
    }

    // Trace initial default building smoothly on load
    highlightBuilding(pinnedLat, pinnedLng, true);
  }

  // tethered cleaning drone Time & Scope Estimator (public dollar costs hidden)
  runEstimate = () => {
    hasCalculated = true;
    const type = document.getElementById('est-type')?.value || 'residential';
    const storeys = parseInt(document.getElementById('est-storeys')?.value || '1', 10);
    const checked = Array.from(document.querySelectorAll('.est-svc:checked'));

    const serviceBaseHours = {
      facade: 1.5,
      roof: 1.5,
      solar: 1.0,
      signage: 1.0,
      driveway: 1.0,
      windows: 1.0,
      spraying: 1.5,
      mapping: 1.5
    };

    let minHours = 0;
    const names = [];
    checked.forEach((cb) => {
      minHours += serviceBaseHours[cb.value] || 1.0;
      names.push(cb.parentElement.textContent.trim());
    });

    if (minHours === 0) {
      minHours = 1.5;
      names.push('General Exterior Wash');
    }

    const b = window.detectedBuilding;
    const lenM = b.lengthM || 18;
    const widM = b.widthM || 12;
    const roofAreaM2 = b.areaM2 || 216;
    const perimeterM = b.perimeterM || 60;
    const estHeightM = storeys === 3 ? 10.5 : storeys === 2 ? 6.8 : 3.4;
    const facadeAreaM2 = Math.round(perimeterM * estHeightM);

    let workHours = 0.5;
    if (checked.some((c) => c.value === 'facade')) workHours += (facadeAreaM2 * 0.75) / 180;
    if (checked.some((c) => c.value === 'roof')) workHours += roofAreaM2 / 240;
    if (checked.some((c) => c.value === 'solar')) workHours += Math.max(40, roofAreaM2 * 0.2) / 160;
    if (checked.some((c) => c.value === 'signage')) workHours += 0.5;
    if (checked.some((c) => c.value === 'driveway')) workHours += 1.0;
    if (checked.some((c) => c.value === 'windows')) workHours += Math.max(0.75, (facadeAreaM2 * 0.25) / 220);
    if (checked.some((c) => c.value === 'spraying')) workHours += Math.max(1.0, roofAreaM2 / 1200);
    if (checked.some((c) => c.value === 'mapping')) workHours += Math.max(1.0, roofAreaM2 / 2500);

    if (checked.length === 0) {
      workHours = Math.max(1.5, (roofAreaM2 / 260) + 0.5);
    }

    const rawHours = Math.max(minHours, workHours);
    const estHoursLow = Math.max(1, Math.round(rawHours * 2) / 2);
    const estHoursHigh = Math.max(estHoursLow + 0.5, Math.round((estHoursLow * 1.25) * 2) / 2);

    const hasWindows = checked.some((c) => c.value === 'windows');
    const hasSpraying = checked.some((c) => c.value === 'spraying');
    const hasMapping = checked.some((c) => c.value === 'mapping');
    const methodParts = [];
    if (storeys >= 2 || type !== 'residential' || checked.some((c) => ['facade', 'roof', 'solar', 'signage'].includes(c.value))) {
      methodParts.push('tethered cleaning drone');
    } else if (!hasSpraying && !hasMapping) {
      methodParts.push('Ground Soft Wash / Rotary');
    }
    if (hasSpraying) methodParts.push('Agricultural Spray Drone');
    if (hasMapping) methodParts.push('Survey & Mapping Drone');
    if (hasWindows) methodParts.push('Wizard Window Cleaner');
    const method = methodParts.join(' + ');

    const planSelect = document.getElementById('est-plan');
    const planVal = planSelect?.value || 'oneoff';
    const planLabel = planSelect?.options[planSelect.selectedIndex]?.text || 'One-Off Clean';
    const baseDisc = parseInt(planSelect?.options[planSelect.selectedIndex]?.dataset?.disc || '0', 10);
    const prepay = Boolean(document.getElementById('est-prepay')?.checked);
    const urgentOrHoliday = Boolean(document.getElementById('est-urgent')?.checked);
    const liveStream = Boolean(document.getElementById('est-livestream')?.checked);
    const prepayDisc = prepay ? 10 : 0;
    const totalDisc = baseDisc + prepayDisc;

    const resultBox = document.getElementById('ai-estimate-result');
    const rangeEl = document.getElementById('est-range');
    const planBadgeEl = document.getElementById('est-plan-badge');
    const dimEl = document.getElementById('est-dimensions');
    const summaryEl = document.getElementById('est-summary');

    if (rangeEl) rangeEl.textContent = `Estimated On-Site Time: ${estHoursLow}–${estHoursHigh} hours`;
    if (planBadgeEl) {
      const notes = [];
      if (totalDisc > 0) {
        const parts = [];
        if (baseDisc > 0) parts.push(`Regular Wash Plan (${baseDisc}% off)`);
        if (prepay) parts.push(`Pay in Advance (+10% off)`);
        notes.push(`✓ ${totalDisc}% Total Discount Applied: ${parts.join(' + ')}${planVal !== 'oneoff' ? ' • Client Portal Included' : ''}`);
      }
      if (urgentOrHoliday) {
        notes.push('Priority Urgent / Public Holiday Booking Selected');
      }
      if (liveStream) {
        notes.push('Live Stream Interest Registered (Coming Soon, free, subject to site mobile coverage)');
      }
      if (notes.length > 0) {
        planBadgeEl.textContent = notes.join(' | ');
        planBadgeEl.style.display = 'block';
      } else {
        planBadgeEl.style.display = 'none';
      }
    }
    if (dimEl) {
      dimEl.textContent = `Building: ${lenM}m L × ${widM}m W × ~${estHeightM}m H (${Number(roofAreaM2).toLocaleString('en-NZ')} m² roof, ${perimeterM}m perimeter)`;
    }
    if (summaryEl) {
      summaryEl.textContent = `Recommended setup: ${method}. Your exact building pin, measurements & selected wash plan are attached to the free quote form below.`;
    }
    if (resultBox) resultBox.style.display = 'block';

    window.lastEstimateMeta = {
      estHours: estHoursLow,
      hasWindows,
      planVal,
      prepay,
      urgentOrHoliday
    };

    const detailsField = document.getElementById('details');
    if (detailsField) {
      const footprintSource = b.customized
        ? 'Client-Adjusted Custom Outline'
        : (b.found ? 'LINZ Exact Roof Outline' : 'Estimated Footprint');
      detailsField.value = [
        `Pinned Property: https://www.google.com/maps?q=${pinnedLat.toFixed(5)},${pinnedLng.toFixed(5)}`,
        `Building Footprint (${footprintSource}): ${lenM}m L x ${widM}m W x ~${estHeightM}m H (${roofAreaM2} m² roof, ${perimeterM}m perimeter)`,
        `Building Type: ${TYPE_LABELS[type] || type}, ${storeys} storey(s)`,
        `Services: ${names.join(', ')}`,
        `Wash Plan: ${planLabel}`,
        `Payment Option: ${prepay ? 'Pay in Advance (+10% Extra Prepay Discount)' : 'Pay per Visit'}`,
        `Booking Priority: ${urgentOrHoliday ? 'URGENT / PUBLIC HOLIDAY (Priority Dispatch)' : 'Standard Scheduling'}`,
        `Live Stream Option: ${liveStream ? 'YES: Interested in Free Live Stream (Coming Soon, subject to site mobile coverage)' : 'No'}`,
        `Total Discount Tier: ${totalDisc}% off`,
        `Recommended Setup: ${method}`,
        `Estimated Time: ${estHoursLow}–${estHoursHigh} hrs`
      ].join('\n');
    }
  };

  const analyseBtn = document.getElementById('analyse-btn');
  if (analyseBtn) {
    analyseBtn.addEventListener('click', runEstimate);
  }

  document.querySelectorAll('.est-svc, #est-storeys, #est-plan, #est-prepay, #est-urgent, #est-livestream').forEach((el) => {
    el.addEventListener('change', () => {
      if (hasCalculated) runEstimate();
    });
  });

  // Pre-select Wash Plan via clean hash (#plan-seasonal, #plan-bimonthly, #plan-monthly) or legacy query
  const urlParams = new URLSearchParams(window.location.search);
  const hashMatch = (window.location.hash || '').match(/^#plan-(seasonal|bimonthly|monthly)$/);
  const prePlan = hashMatch ? hashMatch[1] : urlParams.get('plan');
  const prePay = hashMatch ? '1' : urlParams.get('prepay');
  const estPlanEl = document.getElementById('est-plan');
  const estPrepayEl = document.getElementById('est-prepay');
  if (prePlan && estPlanEl) estPlanEl.value = prePlan;
  if (prePay === '1' && estPrepayEl) estPrepayEl.checked = true;
  if (hashMatch) {
    document.getElementById('pin-property')?.scrollIntoView({ behavior: 'smooth' });
  }

  // Quote Form Submission (Resend API + Admin Panel Inbox via quote.php)
  const form = document.getElementById('quote-form');
  const status = document.getElementById('quote-status');

  if (form && status) {
    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      const btn = form.querySelector('button[type="submit"]');
      const name = form.querySelector('[name="name"]')?.value.trim() || '';
      const contact = form.querySelector('[name="contact"]')?.value.trim() || '';
      const suburb = form.querySelector('[name="suburb"]')?.value.trim() || '';
      const propertyType = form.querySelector('[name="property-type"]')?.value || 'Residential';
      const details = form.querySelector('[name="details"]')?.value.trim() || '';

      if (btn) {
        btn.disabled = true;
        btn.textContent = 'Sending...';
      }
      status.textContent = '';

      try {
        const meta = window.lastEstimateMeta || {};
        const fd = new FormData();
        fd.append('name', name);
        fd.append('contact', contact);
        fd.append('suburb', suburb);
        fd.append('propertyType', propertyType);
        const extraComments = document.getElementById('est-comments')?.value.trim() || '';
        const combinedDetails = extraComments ? (details ? details + '\n\nBuilding Comments: ' + extraComments : 'Building Comments: ' + extraComments) : details;
        fd.append('details', combinedDetails);
        fd.append('estHours', String(meta.estHours || 0));
        fd.append('hasWindows', meta.hasWindows ? '1' : '0');
        fd.append('planVal', meta.planVal || 'oneoff');
        fd.append('prepay', meta.prepay ? '1' : '0');
        fd.append('urgentOrHoliday', meta.urgentOrHoliday ? '1' : '0');
        const photoInput = document.getElementById('est-photos');
        if (photoInput && photoInput.files) {
          Array.from(photoInput.files).slice(0, 5).forEach((f) => fd.append('photos[]', f));
        }
        const res = await fetch('quote.php', {
          method: 'POST',
          body: fd
        });
        const data = await res.json();
        if (res.ok && data.ok) {
          status.textContent = `Thanks, ${name}! Your quote request and property pin have been emailed to our Waikato team. We'll reply within 24 hours.`;
          form.reset();
        } else {
          status.textContent = 'Sorry, something went wrong sending your request. Please call us on 021 022 78755.';
        }
      } catch {
        status.textContent = 'Network error. Please call us directly on 021 022 78755.';
      } finally {
        if (btn) {
          btn.disabled = false;
          btn.textContent = 'Get My Free Quote';
        }
      }
    });
  }
});
