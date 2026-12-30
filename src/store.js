import { randomUUID } from 'node:crypto';
import { mkdir, readFile, rename, writeFile } from 'node:fs/promises';
import path from 'node:path';

function error(status, code, message) {
  return Object.assign(new Error(message), { status, code });
}

function normalized(value) {
  return value.trim().toLocaleLowerCase('fr-FR');
}

export class Store {
  constructor(filePath) {
    this.filePath = filePath;
    this.data = { members: [], trips: [] };
    this.queue = Promise.resolve();
  }

  static async open(filePath) {
    const store = new Store(filePath);
    try {
      const saved = JSON.parse(await readFile(filePath, 'utf8'));
      store.data = {
        members: (Array.isArray(saved.members) ? saved.members : []).map((member) => ({
          travelMode: 'carpool',
          ...member
        })),
        trips: Array.isArray(saved.trips) ? saved.trips : []
      };
    } catch (cause) {
      if (cause.code !== 'ENOENT') {
        throw cause;
      }
      await store.persist();
    }
    return store;
  }

  exclusive(operation) {
    const result = this.queue.then(operation, operation);
    this.queue = result.then(() => undefined, () => undefined);
    return result;
  }

  async persist() {
    await mkdir(path.dirname(this.filePath), { recursive: true });
    const temporary = `${this.filePath}.${process.pid}.tmp`;
    await writeFile(temporary, `${JSON.stringify(this.data, null, 2)}\n`, 'utf8');
    await rename(temporary, this.filePath);
  }

  async getMember(memberId) {
    const member = this.data.members.find((item) => item.id === memberId);
    return member ? structuredClone(member) : null;
  }

  async findMember(firstName, lastInitial) {
    const member = this.data.members.find((item) =>
      normalized(item.firstName) === normalized(firstName) &&
      normalized(item.lastInitial) === normalized(lastInitial)
    );
    return member ? structuredClone(member) : null;
  }

  async listMembers() {
    return structuredClone(this.data.members);
  }

  updateMemberTravelMode(memberId, travelMode) {
    return this.exclusive(async () => {
      if (!['direct', 'carpool'].includes(travelMode)) {
        throw error(400, 'INVALID_TRAVEL_MODE', 'Choisissez le déplacement direct ou le covoiturage.');
      }
      const member = this.data.members.find((item) => item.id === memberId);
      if (!member) {
        throw error(404, 'MEMBER_NOT_FOUND', 'Ce participant n’existe pas.');
      }
      member.travelMode = travelMode;
      await this.persist();
      return structuredClone(member);
    });
  }

  registerMember(input) {
    return this.exclusive(async () => {
      const existing = await this.findMember(input.firstName, input.lastInitial);
      if (existing) {
        return existing;
      }
      const member = {
        id: randomUUID(),
        firstName: input.firstName.trim(),
        lastInitial: input.lastInitial.trim().toLocaleUpperCase('fr-FR'),
        travelMode: 'carpool',
        createdAt: new Date().toISOString()
      };
      this.data.members.push(member);
      await this.persist();
      return structuredClone(member);
    });
  }

  async listTrips() {
    return structuredClone(this.data.trips);
  }

  createTrip(input) {
    return this.exclusive(async () => {
      const conflict = this.data.trips.some((trip) =>
        trip.date === input.date &&
        (trip.driverId === input.driverId || trip.passengers.some((passenger) => passenger.memberId === input.driverId))
      );
      if (conflict) {
        throw error(409, 'ALREADY_BOOKED', 'Vous avez déjà un trajet ou une place réservée à cette date.');
      }
      const trip = {
        id: randomUUID(),
        driverId: input.driverId,
        date: input.date,
        period: input.period,
        seats: input.seats,
        passengers: [],
        createdAt: new Date().toISOString()
      };
      this.data.trips.push(trip);
      await this.persist();
      return structuredClone(trip);
    });
  }

  joinTrip(tripId, memberId) {
    return this.exclusive(async () => {
      const trip = this.data.trips.find((item) => item.id === tripId);
      if (!trip) {
        throw error(404, 'TRIP_NOT_FOUND', 'Ce trajet n’existe pas.');
      }
      if (trip.date < new Date().toISOString().slice(0, 10)) {
        throw error(409, 'TRIP_PAST', 'Ce trajet est déjà passé.');
      }
      if (trip.driverId === memberId) {
        throw error(409, 'OWN_TRIP', 'Vous êtes le conducteur de ce trajet.');
      }
      if (trip.passengers.some((passenger) => passenger.memberId === memberId)) {
        throw error(409, 'ALREADY_JOINED', 'Vous avez déjà réservé cette place.');
      }
      if (trip.passengers.length >= trip.seats) {
        throw error(409, 'TRIP_FULL', 'Ce trajet est complet.');
      }
      const conflict = this.data.trips.some((other) =>
        other.id !== trip.id &&
        other.date === trip.date &&
        (other.driverId === memberId || other.passengers.some((passenger) => passenger.memberId === memberId))
      );
      if (conflict) {
        throw error(409, 'ALREADY_BOOKED', 'Vous avez déjà un trajet ou une place réservée à cette date.');
      }
      trip.passengers.push({ memberId, createdAt: new Date().toISOString() });
      await this.persist();
      return structuredClone(trip);
    });
  }

  leaveTrip(tripId, memberId) {
    return this.exclusive(async () => {
      const trip = this.data.trips.find((item) => item.id === tripId);
      if (!trip) {
        throw error(404, 'TRIP_NOT_FOUND', 'Ce trajet n’existe pas.');
      }
      const index = trip.passengers.findIndex((passenger) => passenger.memberId === memberId);
      if (index === -1) {
        throw error(409, 'NOT_JOINED', 'Vous n’avez pas réservé cette place.');
      }
      trip.passengers.splice(index, 1);
      await this.persist();
      return structuredClone(trip);
    });
  }

  deleteTrip(tripId, memberId) {
    return this.exclusive(async () => {
      const index = this.data.trips.findIndex((item) => item.id === tripId);
      if (index === -1) {
        throw error(404, 'TRIP_NOT_FOUND', 'Ce trajet n’existe pas.');
      }
      if (this.data.trips[index].driverId !== memberId) {
        throw error(403, 'FORBIDDEN', 'Seul le conducteur peut annuler ce trajet.');
      }
      this.data.trips.splice(index, 1);
      await this.persist();
    });
  }
}
